<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Refactor\Hole;
use Phpdup\Reporting\RefactorTestReporter;
use Phpdup\Reporting\Report;
use Phpdup\Util\LineRange;

final class RefactorTestReporterTest extends TestCase
{
    public function testGeneratedMethodArityMatchesProviderRows(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        // Extract the method signature line
        if (preg_match('/public function testAbstractionMatchesEachMember\(([^)]*)\)/', $skeleton, $matches)) {
            $paramList = $matches[1];
            // Count parameters by splitting on commas ( accounting for "Type $name" pairs )
            $paramCount = $paramList === '' ? 0 : count(preg_split('/,\s*/', $paramList));
            $this->assertSame(3, $paramCount, 'Method arity must match hole count: ' . $paramList);
        } else {
            $this->fail('Could not find testAbstractionMatchesEachMember method signature in generated code');
        }
    }

    public function testGeneratedCodePassesPhpLint(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $tmpFile = sys_get_temp_dir() . '/phpdup_test_' . uniqid() . '.php';
        try {
            file_put_contents($tmpFile, $skeleton);
            $result = shell_exec("php -l " . escapeshellarg($tmpFile));
            $this->assertStringContainsString('No syntax errors', $result ?? '');
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testGeneratedCodeWithZeroHolesIsValid(): void
    {
        $cluster = $this->clusterWithNoHoles();
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString('public function testAbstractionMatchesEachMember(', $skeleton);

        $tmpFile = sys_get_temp_dir() . '/phpdup_test_' . uniqid() . '.php';
        try {
            file_put_contents($tmpFile, $skeleton);
            $result = shell_exec("php -l " . escapeshellarg($tmpFile));
            $this->assertStringContainsString('No syntax errors', $result ?? '');
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testSuggestedNameUsedWhenAvailable(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        // Set suggested names on holes
        $cluster->holes[0]->suggestedName = 'userId';
        $cluster->holes[1]->suggestedName = 'recordCount';
        $cluster->holes[2]->suggestedName = 'isActive';

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString('$userId', $skeleton);
        $this->assertStringContainsString('$recordCount', $skeleton);
        $this->assertStringContainsString('$isActive', $skeleton);
    }

    public function testPlaceholderUsedWhenSuggestedNameEmpty(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        // Leave suggestedName empty, use placeholder
        $this->assertSame('', $cluster->holes[0]->suggestedName);
        $this->assertSame('', $cluster->holes[1]->suggestedName);
        $this->assertSame('', $cluster->holes[2]->suggestedName);

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        // Should use placeholders like $__P0, $__P1, $__P2
        $this->assertStringContainsString('$__P0', $skeleton);
        $this->assertStringContainsString('$__P1', $skeleton);
        $this->assertStringContainsString('$__P2', $skeleton);
    }

    public function testInferredTypeUsedInParameter(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $cluster->holes[0]->inferredType = 'int';
        $cluster->holes[1]->inferredType = 'string';
        $cluster->holes[2]->inferredType = 'bool';

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString('int $', $skeleton);
        $this->assertStringContainsString('string $', $skeleton);
        $this->assertStringContainsString('bool $', $skeleton);
    }

    public function testProviderRowsCountMatchesMembers(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        // Two members → two rows in provider
        $this->assertSame(2, substr_count($skeleton, "'member_"));
    }

    public function testProviderRowValuesMatchHoleCount(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        // Each row should have 3 values (one per hole)
        if (preg_match_all("/'member_[^']+' => \[([^\]]+)\]/", $skeleton, $matches)) {
            foreach ($matches[1] as $rowValues) {
                $valueCount = count(array_map('trim', explode(',', $rowValues)));
                $this->assertSame(3, $valueCount, "Each provider row must have 3 values, got: {$rowValues}");
            }
        } else {
            $this->fail('Could not find provider rows in generated code');
        }
    }

    public function testDegradedGapRendersAnnotatedNullNeverSilentEmptyString(): void
    {
        // M2 (review r1): degraded holes carry '' in memory — the old null
        // arm never fired for them and the quote fallback shipped a silent
        // '' provider row where JSON says degraded:true. The fix renders an
        // annotated null: parseable AND honest.
        $cluster = $this->clusterWithNoHoles();
        $cluster->holes = [new Hole('__P0', 'literal', ['10', Hole::MISSING], true)];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString(
            'null /* degraded: observed value was a structural gap */',
            $skeleton,
        );

        // The gapped MEMBER's row shows the marker; its value list must not
        // contain a bare '' entry anywhere.
        $rows = preg_split('/\r?\n/', $skeleton);
        $gapRow = null;
        $cleanRow = null;
        foreach ($rows as $line) {
            if (str_contains($line, 'member_1_')) {
                $gapRow = $line;
            } elseif (str_contains($line, 'member_0_')) {
                $cleanRow = $line;
            }
        }
        $this->assertNotNull($gapRow, 'provider must carry a row per member');
        $this->assertStringContainsString('degraded', (string) $gapRow);
        preg_match("/'member_1_[^']*'\s*=>\s*\[([^\]]*)\]/", (string) $gapRow, $m);
        $this->assertArrayHasKey(1, $m, 'row values parseable');
        $this->assertStringNotContainsString("''", $m[1], 'no silent empty-string provider value');
        $this->assertStringNotContainsString('degraded', (string) $cleanRow, 'clean slots stay plain');
        $this->assertStringContainsString('10', (string) $cleanRow);

        // And the artifact still lints.
        $tmpFile = sys_get_temp_dir() . '/phpdup_test_' . uniqid() . '.php';
        try {
            file_put_contents($tmpFile, $skeleton);
            $result = shell_exec('php -l ' . escapeshellarg($tmpFile));
            $this->assertStringContainsString('No syntax errors', $result ?? '');
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testLegacyMissingStringTakesTheSameAnnotatedNullArm(): void
    {
        // Belt parity with JsonReporter: pre-5.4 cached holes may still
        // carry the '<missing>' impostor string — never ship it as data.
        $cluster = $this->clusterWithNoHoles();
        $cluster->holes = [new Hole('__P0', 'literal', ['<missing>', "'kept'"], true)];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString('null /* degraded', $skeleton);
        $this->assertStringNotContainsString('<missing>', $skeleton);
    }

    public function testCanonicalAbsenceRowOnHonestOptionalHoleProjectsFalse(): void
    {
        // output-S27: the canonical absence row on an optional hole whose
        // evidence is complete is a VERIFIED absence — the retired printable
        // sentinel's exact meaning — so the provider row says `false`, not
        // the degraded annotation.
        $cluster = $this->clusterWithNoHoles();
        $cluster->holes = [new Hole('__O0', 'optional_block', ["'x'", Hole::MISSING], false)];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringNotContainsString('degraded', $skeleton, 'verified absence carries no degradation');
        $rows = preg_split('/\r?\n/', $skeleton);
        $absentRow = null;
        $valueRow  = null;
        foreach ($rows as $line) {
            if (str_contains($line, 'member_1_')) {
                $absentRow = $line;
            } elseif (str_contains($line, 'member_0_')) {
                $valueRow = $line;
            }
        }
        $this->assertNotNull($absentRow, 'provider must carry a row per member');
        $this->assertStringContainsString('false', (string) $absentRow, 'verified-absent member row passes false');
        // output-S35 re-pin (php-dup-finder-output-007) SUPERSEDED by
        // output-S36 (php-dup-finder-output-033, disclosed): the leg here
        // pinned var_export of the observed repr — right doctrine for a
        // DATA column, wrong for THIS one: ParameterSynthesizer::inferType
        // short-circuits every optional_block hole to `bool`, so a string
        // in this slot is a guaranteed TypeError against the extracted
        // function (the finding's second half). The present member now
        // answers the presence question in kind; the statement bytes
        // retire from the row to the JSON/patch surfaces where they are
        // evidence.
        $this->assertMatchesRegularExpression('/=> \[true\],\s*$/', (string) $valueRow, 'present member row passes bare true');
        $this->assertSame([true], $this->evalRow($skeleton, 'member_0_'), 'the true is the real bool, not the word');
    }

    public function testAmbiguousAbsenceRowOnDegradedOptionalHoleStaysAnnotatedNull(): void
    {
        // The other half of the S27 projection law: once the hole is
        // degraded, a canonical '' row may be a never-observed gap — the
        // generator must NOT claim `false` on ambiguous evidence.
        $cluster = $this->clusterWithNoHoles();
        $cluster->holes = [new Hole('__O0', 'optional_block', ["'x'", Hole::MISSING], true)];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString('null /* degraded', $skeleton);
        $this->assertStringNotContainsString("'x', false", $skeleton);
    }

    // ── output-035 (S6): the cluster-name metadata row defuses ────────────────

    public function testClusterNameMetadataRowDefusesFormulaTrigger(): void
    {
        $cluster = new Cluster("=cmd|'/C calc'", [$this->blk('t1.php'), $this->blk('t2.php')], 1.0, false);
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString("Auto-generated by phpdup for cluster '=cmd|'/C calc'.", $skeleton);
        // output-S36 note: the metadata row (docblock) is still the defused
        // name text; the CLASS-NAME code position is now sanitized to a
        // valid identifier (see testOddLegacyIdYieldsValidClassNameMatches
        // StemAndLints) — it is neither raw (unparseable) nor formula-
        // defused (that would inject a leading `'`). Either way this pin
        // holds: the trigger bytes never reach `class Cluster`.
        $this->assertStringNotContainsString("class Cluster'=cmd", $skeleton);
    }

    public function testProviderLabelsAreStructurallyDefusedAtRowStart(): void
    {
        // Regression pin for the label analysis: every provider row already
        // leads with `'member_` — the defuse prefix itself — so a trigger
        // char inside the embedded path is inert and must NOT get a second,
        // mid-token `'`.
        $cluster = new Cluster('DEFUSE', [$this->blk('=evil.php'), $this->blk('t2.php')], 1.0, false);
        $cluster->holes = [new Hole('__P0', 'literal', ['1', '2'])];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertMatchesRegularExpression("/^ +'member_0_=evil\.php/m", $skeleton);
        $this->assertStringNotContainsString("member_0_'=", $skeleton);
    }

    // ── r2 N-1: the header is CODE — ugly display fields must project sanely ──

    public function testSigilCarryingSuggestedNamesRenderSingleDollarHeaders(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        // Exactly what ParameterSynthesizer actually mints in production:
        // names WITH the sigil and PHPDoc spellings for the type.
        $cluster->holes[0]->suggestedName = '$threshold';
        $cluster->holes[0]->inferredType  = 'int';
        $cluster->holes[1]->suggestedName = '$arg';
        $cluster->holes[1]->inferredType  = 'class-string';
        $cluster->holes[2]->suggestedName = '$value';
        $cluster->holes[2]->inferredType  = 'callable|string';

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString(
            'int $threshold, string $arg, callable|string $value',
            $skeleton,
            'sigil passthrough + code-safe type mapping',
        );
        $this->assertStringNotContainsString('$$', $skeleton);
        $this->assertStringNotContainsString('class-string $', $skeleton);
        $this->assertLintClean($skeleton);
    }

    public function testCleanNameHeaderBytesAreUnchangedFromLegacyFormat(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $cluster->holes[0]->suggestedName = '$threshold';
        $cluster->holes[0]->inferredType  = 'int';
        $cluster->holes[1]->suggestedName = '$value';
        $cluster->holes[1]->inferredType  = 'string';

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);
        // The pre-fix render for ALREADY-VALID inputs was "{$type} \${$name}";
        // the projector must reproduce it byte-for-byte.
        $this->assertMatchesRegularExpression(
            '/public function testAbstractionMatchesEachMember\(int \$threshold, string \$value, mixed \$__P2\): void/',
            $skeleton,
        );
    }

    public function testThisBindingFallsBackToPlaceholderAndStaysLintClean(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $cluster->holes[0]->suggestedName = '$this'; // PHP's one forbidden binding

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);
        $this->assertStringNotContainsString('$this,', $skeleton);
        $this->assertStringContainsString('mixed $__P0', $skeleton);
        $this->assertLintClean($skeleton);
    }

    public function testPlainClassVariableNameIsLegalAndStaysUntouched(): void
    {
        // Measured truth, not folklore: the corpus deaths at token "class"
        // came from the TYPE class-string, never from a variable called
        // $class — that is a perfectly legal PHP parameter binding.
        $cluster = $this->clusterWithThreeHoles();
        $cluster->holes[0]->suggestedName = '$class';
        $cluster->holes[0]->inferredType  = 'object';

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);
        $this->assertStringContainsString('object $class', $skeleton);
        $this->assertLintClean($skeleton);
    }

    public function testSanitizerCollisionsGetDeterministicPositionalSuffixes(): void
    {
        $cluster = $this->clusterWithThreeHoles();
        $cluster->holes[0]->suggestedName = '$foo.bar';
        $cluster->holes[1]->suggestedName = '$foo-bar'; // both sanitize to foo_bar

        $skeleton = (new RefactorTestReporter())->buildTest($cluster);
        $this->assertStringContainsString('mixed $foo_bar, mixed $foo_bar_2', $skeleton);
        $this->assertLintClean($skeleton);
    }

    public function testClassContextProviderTypesWidenTheSkeletonFormalToMixed(): void
    {
        // O-11 (output-011): a provider answer of `static`/`self`/`parent` is
        // legal Psalm vocabulary but a FATAL formal (php -l: "Cannot use the
        // static modifier on a parameter" / "Cannot use \"self\" when no
        // class scope is active"). Pre-O-11 this very line projected the raw
        // word into the header; now the sink must render the widened mixed
        // projection and no formal slot may carry the bare keyword.
        foreach (['static', 'self', 'parent', '?self', 'self|null'] as $word) {
            $cluster = $this->clusterWithThreeHoles();
            $cluster->holes[0]->suggestedName = '$expr';
            $cluster->holes[0]->inferredType  = $word;

            $skeleton = (new RefactorTestReporter())->buildTest($cluster);

            $this->assertStringContainsString('mixed $expr', $skeleton,
                "the {$word} formal must widen to mixed");
            foreach (['static', 'self', 'parent'] as $raw) {
                $this->assertDoesNotMatchRegularExpression(
                    '/[(,]\s*\??' . $raw . '\s+\$/i',
                    $skeleton,
                    "a {$raw}-spelled formal must not reach the skeleton header",
                );
            }
            $this->assertLintClean($skeleton);
        }
    }

    // ── output-S35 (php-dup-finder-output-007, CRITICAL): quote-shaped text
    //    is not code — every provider row value is a literal ───────────────

    public function testExpressionShapedObservedValueEmitsAsVarExportDataNotRawCode(): void
    {
        // The SEC repro verbatim in shape: prettyPrintExpr of ANY concat
        // starts and ends on matching quotes, so the retired
        // `^(['"]).*\1$/s` passthrough emitted this observed value as RAW
        // provider code — and PHPUnit evaluates static provider arrays at
        // COLLECTION time, i.e. `--refactor-tests` on a hostile tree was
        // code execution, not report writing.
        $v = "'' . touch('/tmp/phpdup-s35-unit-canary') . ''";
        @unlink('/tmp/phpdup-s35-unit-canary');
        $cluster = $this->clusterWithNoHoles();
        $cluster->holes = [new Hole('__P0', 'subtree', [$v, "'y'"])];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        // 1. The acceptance pin: the value emits as a var_export'd string.
        $this->assertStringContainsString(<<<'PHP'
'\'\' . touch(\'/tmp/phpdup-s35-unit-canary\') . \'\''
PHP, $skeleton);

        // 2. The injection shape is GONE: no row may open its array and
        //    immediately hand the payload back as code.
        $this->assertStringNotContainsString("=> ['' . touch", $skeleton);

        // 3. Round-trip honesty: decoding the emitted literal yields the
        //    observed value byte-for-byte — data, no side effect.
        $literal = $this->firstProviderRowValue($skeleton);
        $decoded = eval('return ' . $literal . ';');
        $this->assertSame($v, $decoded, 'var_export round-trips the observed repr');
        $this->assertFileDoesNotExist('/tmp/phpdup-s35-unit-canary', 'collection must not execute the payload');
        @unlink('/tmp/phpdup-s35-unit-canary'); // mutant runs create it; keep /tmp tidy

        $this->assertLintClean($skeleton);
    }

    public function testQuoteShapedPlainLiteralStaysDataAndIsNotReinterpreted(): void
    {
        // The sink's benign face: an observed string-literal repr `'x'`
        // used to pass through raw, silently re-typing the 3-char observed
        // repr into the 1-char value x at provider collection. Honesty now
        // precedes prettiness: the row carries the observed bytes as data.
        $cluster = $this->clusterWithNoHoles();
        $cluster->holes = [new Hole('__P0', 'literal', ["'x'", "'y'"])];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $decoded = eval('return ' . $this->firstProviderRowValue($skeleton) . ';');
        $this->assertSame("'x'", $decoded, 'the observed repr survives intact as a string');
        $this->assertLintClean($skeleton);
    }

    public function testBareArmsStayAndOnlyTheQuoteHeuristicDied(): void
    {
        // Arm-boundary pin (behavior-unchanged codification): the two bare
        // arms take CLOSED token classes that cannot carry expression
        // syntax; the quote-shaped arm is the one that was removed.
        // (Pairs, not keys: PHP casts numeric-string array keys to int.)
        $cases = [
            ['42', '42'],                                    // int repr → bare
            ['-1.5', '-1.5'],                                // float repr → bare
            ['true', 'true'],                                // closed keyword list
            ['false', 'false'],
            ['null', 'null'],
            ['1e3', "'1e3'"],                                // outside the digit class → literal
            ['0x1F', "'0x1F'"],                              //   (S28 owns type fidelity)
            ['$var', "'\$var'"],                             // identifier repr → literal
        ];
        foreach ($cases as [$observed, $expectedEmit]) {
            $cluster = $this->clusterWithNoHoles();
            $cluster->holes = [new Hole('__P0', 'literal', [$observed, $observed])];
            $skeleton = (new RefactorTestReporter())->buildTest($cluster);
            // One hole → one value per member row.
            $this->assertStringContainsString(
                "[$expectedEmit],",
                $skeleton,
                "arm boundary for observed value {$observed}",
            );
        }
    }

    public function testControlBytesAreScrubbedFromRowValuesAndLabels(): void
    {
        // Util\ControlText doctrine (output-S18 venue, named consumer
        // -S35): the four stream-forging bytes may not ride into a
        // generated file — not in a row value, not smuggled through the
        // member path embedded in the provider label.
        $cluster = new Cluster('CTL_S35', [$this->blk("evil\nname.php"), $this->blk('t2.php')], 1.0, false);
        $cluster->holes = [new Hole('__P0', 'literal', ["a\nb\0c\rd\x1be", "'clean'"])];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringNotContainsString("\x1b", $skeleton, 'ESC must not survive into the artifact');
        $this->assertStringNotContainsString("\0", $skeleton, 'NUL must not survive into the artifact');

        // The gapped member's VALUE row is one physical line: LF/CR inside
        // the quoted literal are substituted, not shipped as raw breaks.
        $valueLine = $this->providerRowLine($skeleton, 'member_0_');
        $this->assertMatchesRegularExpression('/member_0_evil' . preg_quote("\u{FFFD}", '/') . 'name/', $valueLine, 'label carries the scrub marker');
        $this->assertStringContainsString("\u{FFFD}", $valueLine, 'row value carries the scrub marker');

        $decoded = $this->evalRowValues($skeleton, 'member_0_');
        $this->assertSame("a\u{FFFD}b\u{FFFD}c\u{FFFD}d\u{FFFD}e", $decoded[0], 'value round-trips scrubbed');
        $this->assertStringNotContainsString("\x1b", $decoded[0]);

        $this->assertLintClean($skeleton);
    }

    // ── output-S36 (php-dup-finder-output-033): the class name is an
    //    identifier slot — sanitized and EQUAL to the filename stem — and
    //    an optional_block column answers its bool declaration in kind ──

    public function testOddLegacyIdYieldsValidClassEqualToFilenameStem(): void
    {
        // The finding's first half: buildTest() interpolated the RAW id
        // while writeTo() sanitized the filename. Three hostile shapes —
        // a CSV formula (legacy id streams), a Slug-passable dash, an id
        // with bytes outside any identifier class — each must project a
        // lint-clean, stem-matching class. The exact projection SPELLING
        // gets its own pins below; this one holds the contract.
        $ids = ["=cmd|'/C calc'", '9-x', 'legacy id (two)'];
        foreach ($ids as $i => $id) {
            $cluster = new Cluster($id, [$this->blk('t1.php'), $this->blk('t2.php')], 1.0, false);
            $cluster->holes = [new Hole('__P0', 'literal', [(string) ($i + 1), (string) ($i + 2)])];
            $skeleton = (new RefactorTestReporter())->buildTest($cluster);

            $this->assertLintClean($skeleton);
            // The retired raw form (`final class Cluster=cmd|'/C calc'Test`)
            // cannot even be captured by this regex — the assert itself is
            // the mutant tripwire, and the lint pin above fails first.
            $this->assertSame(
                1,
                preg_match('/final class (\w+) extends/', $skeleton, $m),
                "id {$id}: declared class must be a bare identifier capture",
            );
            $class = $m[1];
            $this->assertMatchesRegularExpression(
                '/^[A-Za-z_][A-Za-z0-9_]*$/',
                $class,
                "id {$id}: declared class is a valid PHP identifier",
            );

            $dir = sys_get_temp_dir() . '/phpdup-s36-stem-' . $i . '-' . uniqid();
            try {
                (new RefactorTestReporter())->writeTo($this->report([$cluster]), $dir);
                $files = glob($dir . '/*.php') ?: [];
                $this->assertCount(1, $files, 'exactly one artifact per cluster');
                $this->assertSame(
                    $class,
                    basename($files[0], '.php'),
                    "id {$id}: filename stem equals declared class",
                );
            } finally {
                foreach (glob($dir . '/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir);
            }
        }
    }

    public function testDashBearingIdTightensToIdentifierSafeClassAndStem(): void
    {
        // Slug::safe() is PATH-safe and admits '-', which a PHP identifier
        // is not — so the class projection tightens '-' to '_'. Because
        // declaration and filename come from the SAME derivation, the
        // tightening lands in both or in neither; neither was the bug.
        $cluster = new Cluster('9-x', [$this->blk('t1.php'), $this->blk('t2.php')], 1.0, false);
        $cluster->holes = [new Hole('__P0', 'literal', ['1', '2'])];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString('final class Cluster9_xTest extends', $skeleton);
        $this->assertLintClean($skeleton);

        $dir = sys_get_temp_dir() . '/phpdup-s36-dash-' . uniqid();
        try {
            (new RefactorTestReporter())->writeTo($this->report([$cluster]), $dir);
            $this->assertFileExists($dir . '/Cluster9_xTest.php');
        } finally {
            foreach (glob($dir . '/*.php') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function testModernContentIdClassNameProjectionIsIdentity(): void
    {
        // Shipped artifacts must NOT move (Slug's round-trip law,
        // inherited): current content ids are 'F' + 16 hex (FindingId
        // recipe) — dash-free and Slug-safe — so the new projection is the
        // identity on every id the pipeline mints today.
        $id = 'F09d07b5563d884d1';
        $cluster = new Cluster($id, [$this->blk('t1.php'), $this->blk('t2.php')], 1.0, false);
        $cluster->holes = [new Hole('__P0', 'literal', ['1', '2'])];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString("final class Cluster{$id}Test extends", $skeleton);

        $dir = sys_get_temp_dir() . '/phpdup-s36-hex-' . uniqid();
        try {
            (new RefactorTestReporter())->writeTo($this->report([$cluster]), $dir);
            $this->assertFileExists($dir . "/Cluster{$id}Test.php");
        } finally {
            foreach (glob($dir . '/*.php') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function testOptionalBlockPresenceRowsEmitBareBoolNotStatementRepr(): void
    {
        // The finding's second half: the PRESENT member fell through to
        // var_export, shipping the segment's statement repr INTO the
        // parameter the generator types `bool` — a TypeError the moment
        // the skeleton drove a real extracted function under strict_types.
        $cluster = $this->clusterWithNoHoles();
        $h = new Hole('__O0', 'optional_block', ["if (\$ok) {\n    go();\n}", Hole::MISSING], false);
        $h->inferredType = 'bool';         // production shape (ParameterSynthesizer short-circuit)
        $h->suggestedName = '$include_go'; // production shape (sigil-carrying)
        $cluster->holes = [$h];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertStringContainsString('bool $include_go', $skeleton, 'the slot is declared bool');
        $this->assertMatchesRegularExpression('/=> \[true\],\s*$/', $this->providerRowLine($skeleton, 'member_0_'));
        $this->assertMatchesRegularExpression('/=> \[false\],\s*$/', $this->providerRowLine($skeleton, 'member_1_'));
        $this->assertSame([true], $this->evalRow($skeleton, 'member_0_'), 'real bool true, not the word');
        $this->assertSame([false], $this->evalRow($skeleton, 'member_1_'), 'real bool false, not the word');

        // The statement bytes are GONE from the artifact — they are
        // evidence for the JSON/refactor-patch surfaces, not a bool row.
        $this->assertStringNotContainsString('go();', $skeleton);
        $this->assertStringNotContainsString("'if (", $skeleton);
        $this->assertLintClean($skeleton);
    }

    public function testOptionalBoolArmsCoexistWithDegradedAndUnrecordedGaps(): void
    {
        // Routing-boundary pin (S27/S35 arms stay honest beside the new
        // arm): present → true; degraded structural gap → annotated null;
        // hole with fewer rows than members → unrecorded-row annotation.
        // A bool column may never launder an ambiguous gap into `false`.
        $cluster = new Cluster('OPT_MIX', [$this->blk('t1.php'), $this->blk('t2.php'), $this->blk('t3.php')], 1.0, false);
        $opt = new Hole('__O0', 'optional_block', ['echo 1;', Hole::MISSING], true);
        $opt->inferredType = 'bool';
        $opt->suggestedName = '$include_echo';
        $cluster->holes = [$opt, new Hole('__P0', 'literal', ['1', '2', '3'], false)];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertSame([true, 1], $this->evalRow($skeleton, 'member_0_'), 'present optional + literal');
        $this->assertStringContainsString('structural gap', $this->providerRowLine($skeleton, 'member_1_'));
        $this->assertSame([null, 2], $this->evalRow($skeleton, 'member_1_'), 'degraded gap decodes to null, never false');
        $this->assertStringContainsString('no recorded row', $this->providerRowLine($skeleton, 'member_2_'));
        $this->assertSame([null, 3], $this->evalRow($skeleton, 'member_2_'), 'unrecorded row decodes to null, never false');
        $this->assertStringContainsString('bool $include_echo', $skeleton);
        $this->assertLintClean($skeleton);
    }

    public function testEveryProviderRowSatisfiesItsDeclaredSignature(): void
    {
        // Acceptance "collectable against a stub function", unit venue:
        // parse the generated header, build a stub with EXACTLY the
        // declared parameter types, and invoke it with every decoded row
        // under THIS file's strict_types — the mode the skeleton itself
        // declares. The retired statement-repr-in-bool arm TypeErrors
        // here; that was the whole point of the finding.
        $cluster = $this->clusterWithNoHoles();
        $opt = new Hole('__O0', 'optional_block', ["if (\$x) {\n  y();\n}", Hole::MISSING], false);
        $opt->inferredType = 'bool';
        $opt->suggestedName = '$include_y';
        $int = new Hole('__P0', 'literal', ['10', '20'], false);
        $int->inferredType = 'int';
        $int->suggestedName = '$count';
        $str = new Hole('__P1', 'literal', ["'aa'", "'bb'"], false);
        $str->inferredType = 'string';
        $str->suggestedName = '$tag';
        $cluster->holes = [$opt, $int, $str];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertSame(
            1,
            preg_match('/public function testAbstractionMatchesEachMember\(([^)]*)\): void/', $skeleton, $sig),
            'the header signature must be extractable',
        );
        $this->assertSame('bool $include_y, int $count, string $tag', $sig[1]);
        $stub = eval('return function (' . $sig[1] . ') { return true; };');

        foreach (['member_0_', 'member_1_'] as $prefix) {
            $row = $this->evalRow($skeleton, $prefix);
            $this->assertTrue($stub(...$row), "row {$prefix} must satisfy the declared signature");
        }
        $this->assertLintClean($skeleton);
    }

    // ── output-S20 (php-dup-finder-output-011): the address → row-position
    //    map replaced the per-lookup linear scan in providerRows/rowForId.
    //    These pins hold the map's answer table BYTE-EQUIVALENT to the
    //    retired ascending scan on every tail shape ───────────────────────

    public function testDuplicateMemberIdsResolveToFirstOccurrenceRow(): void
    {
        // Acceptance fixture: two observedValue rows share a key (members
        // 0 and 1 carry the same id — content-equal in the walk). The
        // retired scan returned the FIRST row carrying the address for
        // BOTH members; the map build keeps that with its
        // !array_key_exists guard. An unguarded (last-wins) rebuild flips
        // member_1 to 'second' and member_0 with it — evidence the scan
        // never split.
        $cluster = $this->membersWithIds(['DUP', 'DUP', 'OTHER']);
        $cluster->holes = [new Hole('__P0', 'literal', ['first', 'second', 'third'], false)];
        $skeleton = (new RefactorTestReporter())->buildTest($cluster);

        $this->assertSame(['first'], $this->evalRow($skeleton, 'member_0_'));
        $this->assertSame(
            ['first'],
            $this->evalRow($skeleton, 'member_1_'),
            'duplicate-id member takes the FIRST row, exactly as the linear scan did',
        );
        $this->assertSame(['third'], $this->evalRow($skeleton, 'member_2_'));
        $this->assertStringNotContainsString('second', $skeleton, 'the shadowed duplicate row is never emitted (scan parity)');
    }

    public function testPositionalFallbackKeysResolvePaddedAndShortTailsIdentically(): void
    {
        // The '#N' fallback shape survives in the map: an idless member
        // addresses as '#N' (hand-built-hole case). A hole whose rows run
        // PAST the member count keeps its padded tail unaddressed — those
        // positions enter no map entry, so tail evidence can never shift
        // onto a real member (the scan's behaviour: positions >= count
        // address as '#count…', which no member key equals).
        $padded = $this->membersWithIds(['', '']);
        $padded->holes = [new Hole('__P0', 'literal', ['r0', 'r1', 'r2'], false)];
        $skeleton = (new RefactorTestReporter())->buildTest($padded);

        $this->assertSame(['r0'], $this->evalRow($skeleton, 'member_0_'));
        $this->assertSame(['r1'], $this->evalRow($skeleton, 'member_1_'));
        $this->assertStringNotContainsString('r2', $skeleton, 'tail row past the member count stays unaddressed');

        // The opposite tail: rows run SHORT of the member count. '#1' maps
        // to position 1, which outruns the row list — the same unrecorded
        // row the scan hit by walking off the end (output-S35's honest
        // gap, never the retired silent null).
        $short = $this->membersWithIds(['', '']);
        $short->holes = [new Hole('__P0', 'literal', ['r0'], false)];
        $shortSkeleton = (new RefactorTestReporter())->buildTest($short);

        $this->assertSame(['r0'], $this->evalRow($shortSkeleton, 'member_0_'));
        $this->assertStringContainsString('no recorded row', $this->providerRowLine($shortSkeleton, 'member_1_'));
        $this->assertSame([null], $this->evalRow($shortSkeleton, 'member_1_'));

        // Mixed vector: a real id and a fallback '#N' side by side.
        $mixed = $this->membersWithIds(['A', '']);
        $mixed->holes = [new Hole('__P0', 'literal', ['m0', 'm1'], false)];
        $mixedSkeleton = (new RefactorTestReporter())->buildTest($mixed);

        $this->assertSame(['m0'], $this->evalRow($mixedSkeleton, 'member_0_'));
        $this->assertSame(['m1'], $this->evalRow($mixedSkeleton, 'member_1_'));
    }

    public function testLargeClusterResolvesRowsInLinearTime(): void
    {
        // Acceptance "rough wall-clock" leg (documented either way, per the
        // row): providerRows + rowForId make O(m·h) comparisons for the
        // whole table. Comparison counts for THIS shape (400 members × 4
        // holes, ids aligned so each lookup walks to its own position): the
        // retired scan performed Σ(i+1)·h = 320,800 address comparisons and
        // measured 24.6 ms on this machine (91.5 ms at m=800 — the 4× of
        // quadratic); the map costs 400 insertions + 1,600 single hash
        // reads, measured 3.5 ms (6.9 ms at m=800 — linear), the residue
        // being the repr()/var_export cost every implementation pays. The
        // best-of-3 ceiling below sits ~3.5× over the new floor and ~2×
        // UNDER the retired quadratic's own floor on this class of machine;
        // it bounds the regression class, not constant factors. The row
        // count and head/tail alignment asserts keep the leg non-vacuous.
        $cluster = $this->membersWithIds(array_map(
            static fn (int $i): string => 'ID' . $i,
            range(0, 399),
        ));
        $holes = [];
        for ($h = 0; $h < 4; $h++) {
            $vals = [];
            foreach ($cluster->members as $i => $m) {
                $vals[] = 'v' . $i;
            }
            $holes[] = new Hole('__P' . $h, 'literal', $vals, false);
        }
        $cluster->holes = $holes;
        $reporter = new RefactorTestReporter();

        $bestMs = INF;
        for ($run = 0; $run < 3; $run++) {
            $start = hrtime(true);
            $skeleton = $reporter->buildTest($cluster);
            $bestMs = min($bestMs, (hrtime(true) - $start) / 1e6);
        }

        $this->assertSame(400, substr_count($skeleton, "'member_"), 'one provider row per member');
        $this->assertSame(['v0', 'v0', 'v0', 'v0'], $this->evalRow($skeleton, 'member_0_'));
        $this->assertSame(
            ['v399', 'v399', 'v399', 'v399'],
            $this->evalRow($skeleton, 'member_399_'),
            'the last member still addresses its own last row',
        );
        $this->assertLessThan(
            12.0,
            $bestMs,
            'provider build must stay linear-ish: 400 members x 4 holes took ' . round($bestMs, 1) . ' ms',
        );
    }

    /**
     * output-S20 fixture: members with PRESET ids ('' keeps the positional
     * '#N' fallback addressing of hand-built holes). One shared tiny AST —
     * the provider build only reads id/location.
     *
     * @param list<string> $ids
     */
    private function membersWithIds(array $ids): Cluster
    {
        $stmts = (new \Phpdup\Parsing\AstParser())->parseCode('<?php $x;');
        $members = [];
        foreach ($ids as $i => $id) {
            $block = new Block(
                file: 'member' . $i . '.php',
                range: new LineRange(1, 1),
                kind: 'method',
                namespace: null, class: null, name: null,
                ast: $stmts[0],
            );
            $block->id = $id;
            $members[] = $block;
        }
        return new Cluster('IDS_TEST', $members, 1.0, false);
    }

    /** First `=> [v, ...]` row value token of the provider. */
    private function firstProviderRowValue(string $skeleton): string
    {
        $this->assertSame(
            1,
            preg_match("/=> \\[('(?:\\\\.|[^'\\\\])*')/", $skeleton, $m),
            'a string-literal row value must be extractable',
        );
        return $m[1];
    }

    /** @return string the full physical line of the provider row. */
    private function providerRowLine(string $skeleton, string $labelPrefix): string
    {
        foreach (preg_split('/\r?\n/', $skeleton) as $line) {
            if (str_contains($line, $labelPrefix)) {
                return $line;
            }
        }
        $this->fail("row {$labelPrefix} missing from the provider");
    }

    /** @return list<string> every string row value on that row, eval'd. */
    private function evalRowValues(string $skeleton, string $labelPrefix): array
    {
        $line = $this->providerRowLine($skeleton, $labelPrefix);
        $this->assertSame(1, preg_match('/=> \[(.*)\],?$/', $line, $m), 'row array extractable');
        $out = [];
        foreach (explode(',', $m[1]) as $token) {
            $token = trim($token);
            if ($token !== '' && $token[0] === "'") {
                $out[] = (string) eval('return ' . $token . ';');
            }
        }
        return $out;
    }

    /**
     * output-S36: decode one provider row to real PHP values (the bools,
     * ints and strings it declares) — {@see evalRowValues()} only returns
     * the string tokens, which is exactly the blind spot this helper
     * closes: `'true'` vs true is the finding.
     *
     * @return list<mixed>
     */
    private function evalRow(string $skeleton, string $labelPrefix): array
    {
        $line = $this->providerRowLine($skeleton, $labelPrefix);
        $this->assertSame(1, preg_match('/=> \[(.*)\],\s*$/', $line, $m), 'row array must be extractable');
        $row = eval('return [' . $m[1] . '];');
        $this->assertIsArray($row);
        /** @var list<mixed> $row */
        return $row;
    }

    /**
     * Minimal Report wrapper — writeTo() is the PUBLIC artifact
     * contract (filename stem), so the stem-equality pins build through
     * it, not through the filename string.
     *
     * @param list<Cluster> $clusters
     */
    private function report(array $clusters): Report
    {
        return new Report(2, 2, 0, $clusters, Config::defaults([]));
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function assertLintClean(string $skeleton): void
    {
        $tmpFile = sys_get_temp_dir() . '/phpdup_r2pin_' . uniqid() . '.php';
        try {
            file_put_contents($tmpFile, $skeleton);
            $result = shell_exec('php -l ' . escapeshellarg($tmpFile) . ' 2>&1');
            $this->assertStringContainsString('No syntax errors', $result ?? '', 'skeleton must parse');
        } finally {
            @unlink($tmpFile);
        }
    }

    // ── fixtures ────────────────────────────────────────────────────────────

    private function clusterWithThreeHoles(): Cluster
    {
        $blocks = [$this->blk('test1.php'), $this->blk('test2.php')];
        $cluster = new Cluster('THREE_HOLE_TEST', $blocks, 0.85, false);
        $cluster->holes = [
            new Hole('__P0', 'literal', ['1', '2']),
            new Hole('__P1', 'identifier', ['$a', '$b']),
            new Hole('__P2', 'name', ['foo', 'bar']),
        ];
        return $cluster;
    }

    private function clusterWithNoHoles(): Cluster
    {
        $blocks = [$this->blk('test1.php'), $this->blk('test2.php')];
        return new Cluster('NO_HOLES_TEST', $blocks, 1.0, false);
    }

    private function blk(string $file): Block
    {
        $stmts = (new \Phpdup\Parsing\AstParser())->parseCode('<?php $x;');
        return new Block(
            file: $file,
            range: new LineRange(1, 1),
            kind: 'method',
            namespace: null, class: null, name: null,
            ast: $stmts[0],
        );
    }
}
