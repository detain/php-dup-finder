<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Parsing\AstParser;
use Phpdup\Refactor\AntiUnifier;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\HoleCoverage;
use Phpdup\Refactor\ParameterSynthesizer;
use Phpdup\Refactor\PatternRecognizer;
use Phpdup\Refactor\SignatureBuilder;

final class AntiUnifierTest extends TestCase
{
    public function testThresholdAndRoleHolesAreRecovered(): void
    {
        $cluster = $this->clusterFor([
            'function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); } }',
            'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); } }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertCount(2, $cluster->holes);

        $intHole = null;
        $stringHole = null;
        foreach ($cluster->holes as $h) {
            $values = array_values(array_unique($h->observedValues));
            sort($values);
            if ($values === ['10', '20']) {
                $intHole = $h;
            }
            if ($values === ["'admin'", "'moderator'"]) {
                $stringHole = $h;
            }
        }
        $this->assertNotNull($intHole, 'expected a hole with observed values 10 and 20');
        $this->assertNotNull($stringHole, 'expected a hole with observed values "admin" and "moderator"');
        $this->assertSame('int',    $intHole->inferredType);
        $this->assertSame('string', $stringHole->inferredType);

        $this->assertNotNull($cluster->signature);
        $this->assertStringContainsString('notifyBy', (string)$cluster->signature);
    }

    public function testThreeMembersAccumulateObservedValues(): void
    {
        $cluster = $this->clusterFor([
            'function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); } }',
            'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); } }',
            'function notifyLow($u, $s) { if ($s > 30) { send("editor", $u); } }',
        ]);

        (new AntiUnifier())->unify($cluster);

        foreach ($cluster->holes as $h) {
            // every hole must have one observed value per member
            $this->assertCount(3, $h->observedValues, "hole {$h->placeholder} ({$h->kind}) has " . count($h->observedValues) . ' observations');
        }
    }

    // ---- output-S28: float repr via var_export (int/float typing honesty) ----

    public function testIntegralFloatLiteralHoleReprsFloatHonestly(): void
    {
        // The old (string) cast rendered these Float_ members as ['1','2']
        // — identical rows to int literals, so the synthesizer typed the
        // float hole 'int'. var_export keeps the decimal point.
        $cluster = $this->clusterFor([
            'function f($x) { return finish(1.0, $x); }',
            'function f($x) { return finish(2.0, $x); }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);

        $rows = $this->floatRows($cluster);
        sort($rows, SORT_STRING);
        $this->assertSame(['1.0', '2.0'], $rows);

        $hole = $this->holeCarrying($cluster, '1.0');
        $this->assertSame('float', $hole->inferredType);
    }

    public function testFloatVsIntLiteralHoleCarriesBothSpellings(): void
    {
        // 1.0 vs 1 diverge at class level → 'subtree' hole; the rows must
        // show both spellings so union typing sees int AND float.
        $cluster = $this->clusterFor([
            'function f($x) { return $x * 1.0; }',
            'function f($x) { return $x * 1; }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);

        $rows = $this->floatRows($cluster);
        sort($rows, SORT_STRING);
        $this->assertSame(['1', '1.0'], $rows);

        $hole = $this->holeCarrying($cluster, '1.0');
        $this->assertSame('subtree', $hole->kind);
        $this->assertSame('int|float', $hole->inferredType);
    }

    public function testLargeFloatReprIsExponentShapedAndTypesFloat(): void
    {
        $cluster = $this->clusterFor([
            'function f($x) { return finish(1.0e25, $x); }',
            'function f($x) { return finish(2.0e25, $x); }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);

        $rows = $this->floatRows($cluster);
        sort($rows, SORT_STRING);
        $this->assertSame(['1.0E+25', '2.0E+25'], $rows);

        $hole = $this->holeCarrying($cluster, '1.0E+25');
        $this->assertSame('float', $hole->inferredType);
    }

    public function testFloatReprStableUnderPrecision14And17(): void
    {
        // The acceptance inis: (string)-cast repr drifted between the two
        // (0.1 → '0.1' vs '0.10000000000000001'); var_export rides
        // serialize_precision (-1, shortest round-trip) instead and must
        // produce byte-equal hole rows under both settings.
        $codes = [
            'function f($x) { return finish(0.1, $x); }',
            'function f($x) { return finish(1.0e25, $x); }',
        ];

        $rowsByPrecision = [];
        $old = (string)ini_get('precision');
        try {
            foreach (['14', '17'] as $p) {
                ini_set('precision', $p);
                $cluster = $this->clusterFor($codes);
                (new AntiUnifier())->unify($cluster);
                $rows = $this->floatRows($cluster);
                sort($rows, SORT_STRING);
                $rowsByPrecision[$p] = $rows;
            }
        } finally {
            ini_set('precision', $old);
        }

        $this->assertSame(['0.1', '1.0E+25'], $rowsByPrecision['14']);
        $this->assertSame($rowsByPrecision['14'], $rowsByPrecision['17']);
    }

    /** @return list<string> every observed row across all holes */
    private function floatRows(Cluster $cluster): array
    {
        $rows = [];
        foreach ($cluster->holes as $h) {
            foreach ($h->observedValues as $v) {
                if ($v !== Hole::MISSING) {
                    $rows[] = $v;
                }
            }
        }
        return $rows;
    }

    private function holeCarrying(Cluster $cluster, string $row): Hole
    {
        foreach ($cluster->holes as $h) {
            if (in_array($row, $h->observedValues, true)) {
                return $h;
            }
        }
        $this->fail("no hole carries observed row '{$row}'");
    }

    // ---- output-018 (O-16): repr()'s catch is narrowed to the printer's
    // degradation lane — placeholders survive, programming errors stay loud ----

    /**
     * Invoke the private repr() directly. The crafted nodes below cannot
     * ride a parsed tree (an `Expr\Error` only appears in degraded parses,
     * a foreign node type never does), so reflection is the honest venue.
     */
    private function reprOf(Node $node): string
    {
        $ref = new \ReflectionMethod(AntiUnifier::class, 'repr');
        $repr = $ref->invoke(new AntiUnifier(), $node);
        $this->assertIsString($repr);
        return $repr;
    }

    public function testOrdinaryExprStillFormatsThroughThePrinter(): void
    {
        // Happy lane untouched by the narrowing: a parseable expression
        // renders through prettyPrintExpr exactly as before.
        $parser = new AstParser();
        $stmts  = $parser->parseCode('<?php foo(1, $bar);');
        $this->assertNotNull($stmts);
        $this->assertInstanceOf(Node\Stmt\Expression::class, $stmts[0]);

        $this->assertSame('foo(1, $bar)', $this->reprOf($stmts[0]->expr));
    }

    public function testUnprintableErrorNodeStillMintsTheTypePlaceholder(): void
    {
        // The step's acceptance: a raising node still emits `<Type>`. An
        // `Expr\Error` makes the printer throw \LogicException (which is an
        // \Exception) — the degradation lane stays open, so the hole row is
        // the honest placeholder, not a crash and not a disguised fragment.
        $this->assertSame('<Expr_Error>', $this->reprOf(new Node\Expr\Error()));
    }

    public function testForeignNodeTypePrintErrorStaysLoud(): void
    {
        // The swallowed programming error the finding named: a node type the
        // printer has no renderer for raises \Error (undefined p-method).
        // The old broad catch (\Throwable) disguised it as a placeholder
        // that reads like a real observation; after O-16 it propagates.
        $node = new class extends Node\Expr {
            public function getType(): string
            {
                return 'UnprintableForeign';
            }

            /** @return list<string> */
            public function getSubNodeNames(): array
            {
                return [];
            }
        };

        $this->expectException(\Error::class);
        $this->reprOf($node);
    }

    public function testStrategyPatternIsTagged(): void
    {
        $cluster = $this->clusterFor([
            'function f($x) { return $this->validate($x); }',
            'function f($x) { return $this->compile($x); }',
        ]);
        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);
        (new PatternRecognizer())->tag($cluster);

        // exactly one hole — the method name — so strategy tag should fire
        $this->assertContains('strategy', $cluster->patternTags);
    }

    public function testStmtArraysOfDifferentLengthsProduceOptionalBlockHoles(): void
    {
        // Same skeleton, but the second function is missing the last two
        // statements. With type-3 detection on, AntiUnifier should emit
        // optional_block holes for the trailing pair.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); }',
            'function short() { a(); b(); c(); }',
        ]);

        (new AntiUnifier(optionalBlocksEnabled: true))->unify($cluster);

        $optionals = array_values(array_filter(
            $cluster->holes,
            static fn($h) => $h->kind === 'optional_block',
        ));
        $this->assertCount(2, $optionals, 'two trailing statements should each become optional_block holes');

        // Each optional hole should have exactly one canonical absence row
        // per member that lacked the segment, plus the seed's repr for the
        // member that had it (output-S27: Hole::MISSING is the row).
        foreach ($optionals as $hole) {
            $absent = array_filter($hole->observedValues, static fn($v) => $v === Hole::MISSING);
            $this->assertCount(1, $absent, "{$hole->placeholder}: exactly one member should carry the canonical absence row");
            $this->assertCount(2, $hole->observedValues, 'one observed value per cluster member');
        }
    }

    public function testOptionalBlocksDisabledFallsBackToWholeArrayHole(): void
    {
        // Same fixture as the previous test, but with the feature off.
        // The legacy code path should kick in: differing array lengths →
        // a single subtree hole rather than per-statement optional holes.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); }',
            'function short() { a(); b(); c(); }',
        ]);

        (new AntiUnifier(optionalBlocksEnabled: false))->unify($cluster);

        foreach ($cluster->holes as $h) {
            $this->assertNotSame('optional_block', $h->kind, 'no optional_block holes when feature is disabled');
        }
        $this->assertNotEmpty($cluster->holes, 'legacy whole-array subtree hole should still form');
    }

    public function testOptionalBlocksMaxPerClusterCapsSegments(): void
    {
        // Five trailing-statement gaps would exceed the cap of 2; the unifier
        // should fall back to a whole-array hole instead.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); f(); g(); }',
            'function short() { a(); b(); }',
        ]);

        (new AntiUnifier(optionalBlocksEnabled: true, optionalBlocksMaxPerCluster: 2))->unify($cluster);

        $optionals = array_filter(
            $cluster->holes,
            static fn($h) => $h->kind === 'optional_block',
        );
        $this->assertCount(0, $optionals, 'cap exceeded — should fall back to a whole-array hole');
    }

    public function testSeedIsTheLargestMember(): void
    {
        // Place the longer block second; AntiUnifier must still pick it as
        // the seed so the optional_block holes form for the missing tail
        // (instead of the alignment failing because the seed is the shorter
        // member). After unification, observed values are remapped to the
        // original cluster.members order, so member[0] is the short one.
        $cluster = $this->clusterFor([
            'function short() { a(); b(); c(); }',
            'function long()  { a(); b(); c(); d(); e(); }',
        ]);

        (new AntiUnifier(optionalBlocksEnabled: true))->unify($cluster);

        $optionals = array_values(array_filter(
            $cluster->holes,
            static fn($h) => $h->kind === 'optional_block',
        ));
        $this->assertCount(2, $optionals);

        // Member 0 (the short function) carries the canonical absence row;
        // member 1 (the long one) had each segment.
        foreach ($optionals as $hole) {
            $this->assertSame(Hole::MISSING, $hole->observedValues[0], 'short member is index 0; should be the canonical absence row');
            $this->assertNotSame(Hole::MISSING, $hole->observedValues[1], 'long member is index 1; should have the stmt');
        }
    }

    /** @param list<string> $functions */
    private function clusterFor(array $functions): Cluster
    {
        $parser = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks = [];
        foreach ($functions as $i => $code) {
            $stmts = $parser->parseCode('<?php ' . $code);
            $extracted = $extractor->extract("test{$i}.php", $stmts);
            $this->assertNotEmpty($extracted);
            $blocks[] = $extracted[0];
        }
        return new Cluster('TEST', $blocks, 1.0, false);
    }

    public function testGetLastHolePathsReturnsHoleIdToPathMap(): void
    {
        $cluster = $this->clusterFor([
            'function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); } }',
            'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); } }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $paths = $antiUnifier->getLastHolePaths();
        $this->assertNotEmpty($paths, 'hole paths should not be empty after unify');

        foreach ($paths as $holeId => $path) {
            $this->assertIsString($holeId);
            $this->assertIsArray($path);
            $this->assertNotEmpty($path);
        }

        $this->assertNotEmpty($cluster->holePaths, 'cluster.holePaths should be populated');
        $this->assertSame($paths, $cluster->holePaths);
    }

    // ── item 5.4(b): structural gaps are Hole::MISSING + degraded, not text ──

    public function testWholeArrayFallbackHoleRecordsGapsNotMissingStrings(): void
    {
        // Differing statement-count with optional-block detection OFF: the
        // legacy fallback makes one subtree hole over the whole `stmts`
        // array, passing null for BOTH template and member nodes. Pre-5.4
        // that emitted the string '<missing>' as each member's "observed
        // value"; now the values are structural gaps and the hole says so.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); }',
            'function long()  { a(); b(); c(); }',
        ]);

        (new AntiUnifier(optionalBlocksEnabled: false))->unify($cluster);

        $this->assertNotEmpty($cluster->holes);
        foreach ($cluster->holes as $h) {
            $this->assertNotContains(
                '<missing>',
                $h->observedValues,
                "hole {$h->placeholder} leaked the legacy impostor string",
            );
            $this->assertTrue($h->degraded, "hole {$h->placeholder} should be degraded");
            $this->assertSame(['', ''], $h->observedValues);
        }
    }

    public function testXorNullSubnodeHoleIsDegradedGapEvidence(): void
    {
        // Same statement class on both sides, but one member's `expr`
        // subnode is null (bare return) → the xor-null path creates a hole
        // without ever observing the template node.
        $cluster = $this->clusterFor([
            'function f($x) { return $x + 1; }',
            'function f($x) { return; }',
        ]);

        (new AntiUnifier())->unify($cluster);

        $gapped = array_values(array_filter($cluster->holes, static fn($h) => $h->degraded));
        $this->assertNotEmpty($gapped, 'the missing expr slot must produce degraded evidence');
        foreach ($gapped as $h) {
            $this->assertNotContains('<missing>', $h->observedValues);
        }
    }

    public function testCompleteAgreementHolesAreNotDegraded(): void
    {
        // The plain literal-hole fixture: every member was truly observed,
        // so degraded stays false and no gap markers appear anywhere.
        $cluster = $this->clusterFor([
            'function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); } }',
            'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); } }',
        ]);

        (new AntiUnifier())->unify($cluster);

        $this->assertNotEmpty($cluster->holes);
        foreach ($cluster->holes as $h) {
            $this->assertFalse($h->degraded);
            $this->assertNotContains('', $h->observedValues);
        }
    }

    // ── item 5.4(d): mined function names for unnamed template bodies ────────

    public function testMinedNameFromHoleFreeBodyStatements(): void
    {
        // Two anonymous `if` blocks: the ONLY member-name pool is empty, so
        // pre-5.4 the signature was forced to extractedFunction. The call
        // graph outside the holes (the threshold literal differs) says
        // "send" — and with a lone property read, its subject "limit".
        $cluster = $this->ifClusterFor([
            'if ($s > 1) { $m->notify($s, $m->limit); }',
            'if ($s > 2) { $m->notify($s, $m->limit); }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertStringContainsString('function notifyLimit(', (string)$cluster->signature);
    }

    public function testMinedNameStaysSilentOnAmbiguousCallees(): void
    {
        // Two callees with equal weight → no strict winner → honest fallback,
        // never a coin flip.
        $cluster = $this->ifClusterFor([
            'if ($s > 1) { send($s); page($s); }',
            'if ($s > 2) { send($s); page($s); }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertStringContainsString('extractedFunction', (string)$cluster->signature);
    }

    public function testCalleeNameInsideAHoleNeverLeaksIntoTheMining(): void
    {
        // The only call site differs between members (validate vs compile),
        // so its Identifier is a hole — the mined pool must come up EMPTY
        // (using the seed's callee would bake one member's data into the
        // shared name) and the signature falls back.
        $cluster = $this->ifClusterFor([
            'if ($x) { $m->validate($x); }',
            'if ($x) { $m->compile($x); }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertStringContainsString('extractedFunction', (string)$cluster->signature);
        $this->assertStringNotContainsString('validate', (string)$cluster->signature);
        $this->assertStringNotContainsString('compile', (string)$cluster->signature);
    }

    public function testNamedMembersNeverTakeTheMiningPath(): void
    {
        // Regression lock for the byte-identity claim: clusters WITH member
        // names keep the historical longest-prefix suggestion untouched.
        $cluster = $this->clusterFor([
            'function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); logAudit($u); } }',
            'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); logAudit($u); } }',
        ]);

        (new AntiUnifier())->unify($cluster);
        (new ParameterSynthesizer())->synthesize($cluster);
        (new SignatureBuilder())->buildSignature($cluster);

        $this->assertStringContainsString('notifyBy', (string)$cluster->signature);
    }

    /** @param list<string> $codes each an `if` statement body source */
    private function ifClusterFor(array $codes): Cluster
    {
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1);
        $blocks    = [];
        foreach ($codes as $i => $code) {
            $stmts     = $parser->parseCode('<?php ' . $code);
            $extracted = $extractor->extract("if{$i}.php", $stmts);
            $this->assertNotEmpty($extracted, "expected an if-kind block for: {$code}");
            $block = $extracted[0];
            $this->assertSame('', (string)$block->name, 'precondition: if-blocks carry no name to suggest from');
            $blocks[] = $block;
        }
        return new Cluster('IFTEST', $blocks, 1.0, false);
    }

    // ── output-S25 (php-dup-finder-output-014): seed trials carry forward ────

    public function testTrialPathNeverDeepClonesTheSeedTemplate(): void
    {
        $file   = (new \ReflectionClass(AntiUnifier::class))->getFileName();
        $this->assertIsString($file);
        $source = (string)file_get_contents($file);

        // Structure check (grep-as-spy on the compiled unit): every walk of
        // a >=3-member cluster runs through the seed-search methods, so the
        // trial path is clone-free exactly when these bodies are clone-free.
        $bodyOf = static function (string $method) use ($source): string {
            $ref   = new \ReflectionMethod(AntiUnifier::class, $method);
            $lines = array_slice(
                explode("\n", $source),
                (int)$ref->getStartLine() - 1,
                (int)$ref->getEndLine() - (int)$ref->getStartLine() + 1,
            );
            return implode("\n", $lines);
        };

        foreach (['pickBestSeed', 'rankSeedCandidates', 'trialUnify'] as $method) {
            $this->assertStringNotContainsString(
                'deepClone',
                $bodyOf($method),
                "$method must not clone the template — walk() only reads it",
            );
        }

        // The second half of the finding: unify() must not re-walk after the
        // search — all walking happens inside the carried candidate trials.
        $this->assertStringNotContainsString('$this->walk(', $bodyOf('unify'));

        // The ONLY Normalizer::deepClone call sites left are the two
        // legitimate ones in unify(): the single-member template and the
        // mutation-ready generalizedAst.
        $this->assertSame(2, substr_count($source, 'Normalizer::deepClone('));
        $this->assertSame(2, substr_count($bodyOf('unify'), 'Normalizer::deepClone('));
    }

    public function testGeneralizedAstRemainsAFreshCloneOfTheCarriedSeed(): void
    {
        // Winner carries forward, but the template the consumers receive is
        // still a private deep copy — ApplyExtractor may mutate it without
        // touching the member's own AST.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); }',
            'function mid()   { a(); b(); c(); d(); }',
            'function short() { a(); b(); c(); }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $this->assertSame(3, $antiUnifier->getLastWalkCount(), 'three candidate walks, zero discarded re-walks');
        $this->assertSame([], $cluster->holes, 'the zero-hole seed wins exactly as before the refactor');

        $seed = $cluster->members[2];
        $this->assertNotNull($seed->ast);
        $this->assertNotNull($cluster->generalizedAst);
        $this->assertNotSame($seed->ast, $cluster->generalizedAst);

        $printer = new Standard();
        $this->assertSame(
            trim($printer->prettyPrint([$seed->ast])),
            trim($printer->prettyPrint([$cluster->generalizedAst])),
        );
    }

    /**
     * @param list<string> $codes
     * @param array<string, mixed> $opts
     * @param array{seed_matches: list<int>, generalizedAst: string, holes: list<array{0: string, 1: string, 2: list<string>, 3: bool}>, holePaths: array<string, list<int|string>>} $expect
     *
     * @dataProvider preChangeSeedPins
     */
    public function testSeedAndHoleSetAreIdenticalToPreChange(
        array $codes,
        array $opts,
        array $expect,
        int $walks,
    ): void {
        $cluster = $this->clusterFor($codes);

        $antiUnifier = new AntiUnifier(...$opts);
        $antiUnifier->unify($cluster);

        $printer = new Standard();
        $ast     = $cluster->generalizedAst;
        $this->assertNotNull($ast);
        $printed = trim($printer->prettyPrint([$ast]));
        $this->assertSame($expect['generalizedAst'], $printed);

        $matches = [];
        foreach ($cluster->members as $i => $member) {
            if ($member->ast !== null && trim($printer->prettyPrint([$member->ast])) === $printed) {
                $matches[] = $i;
            }
        }
        $this->assertSame($expect['seed_matches'], $matches, 'chosen seed must be the pre-change pick');

        $holes = [];
        foreach ($cluster->holes as $h) {
            $holes[] = [$h->placeholder, $h->kind, $h->observedValues, $h->degraded];
        }
        $this->assertSame($expect['holes'], $holes, 'hole set must be identical to pre-change');

        // ApplyExtractor wire shape: holeId => path, unchanged.
        $this->assertSame($expect['holePaths'], $cluster->holePaths);
        $this->assertSame($expect['holePaths'], $antiUnifier->getLastHolePaths());

        $this->assertSame(
            $walks,
            $antiUnifier->getLastWalkCount(),
            'one walk per candidate with the winner carried — no discarded re-walk',
        );
    }

    // ── output-S26 (php-dup-finder-output-018): hole-row contract ────────────
    //    + output-S27 (019): one canonical absence row end-to-end ─────────────
    //
    // observedValues is ONE ROW PER CLUSTER MEMBER, in cluster order. A row
    // the walk could not honestly fill is the explicit absence row
    // (Hole::MISSING — ''); a never-gathered observation degrades the hole,
    // a verified optional-segment absence does not (1.7). It is never
    // silently back-filled with the seed's repr, and the retired printable
    // sentinel exists nowhere in the data — reporters project it. The
    // seed-remap swap runs unconditionally over those placeholder rows.

    public function testHoleBornAfterDivergenceKeepsOneRowPerMemberWithExplicitGaps(): void
    {
        // The seed's first statement becomes a value hole for members t/c
        // (a(1) vs a(3)), so a hole born later for the b-segment is never
        // reached by t/c — their rows must be explicit gaps, not the old
        // seed-repr back-record that claimed agreement where none was seen
        // (output-018 leg a1).
        $cluster = $this->clusterFor([
            'function s26_d($x) { a(3); b(1); }',
            'function s26_t($x) { a(1); b(1); }',
            'function s26_c($x) { a(2); b(1); }',
            'function s26_r($x) { return 7; }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $holes = [];
        foreach ($cluster->holes as $h) {
            $holes[] = [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()];
        }

        $this->assertSame([
            ['__P0', 'literal',        ['3', '1', '2', ''],      true],
            ['__O1', 'optional_block', ['a(3);', '', '', ''],    true],
            ['__O2', 'optional_block', ['b(1);', 'b(1);', 'b(1);', ''], true],
        ], $holes);

        // Density: every hole carries a row for every member.
        $count = count($cluster->members);
        foreach ($cluster->holes as $h) {
            $this->assertCount($count, $h->observedValues, $h->placeholder . ' must stay dense');
        }

        // ApplyExtractor wire shape unchanged: holeId => template-relative path.
        $this->assertSame([
            '__P0' => ['stmts', 0, 'expr', 'args', 0, 'value'],
            '__O1' => ['stmts', 0],
            '__O2' => ['stmts', 1],
        ], $antiUnifier->getLastHolePaths());
    }

    public function testMemberExtrasDegradeNewlyBornHolesWithoutTouchingRows(): void
    {
        // The middle member's `return 7;` is behavior the optional-segment
        // alignment silently drops — the hole born beside it degrades, but
        // its rows stay purely verified-absence evidence (no gap row is
        // invented for what the template simply never aligned to). output-
        // S27: the verified-absence row IS Hole::MISSING now; the dropped
        // statement rides the flag, not a fabricated extra row.
        $cluster = $this->clusterFor([
            'function s26_e0($x) { a(1); b(1); c(1); }',
            'function s26_e1($x) { return 7; }',
            'function s26_e2($x) { a(2); b(1); c(1); }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $this->assertCount(1, $cluster->holes);
        $hole = $cluster->holes[0];
        $this->assertSame('__O0', $hole->placeholder);
        $this->assertSame('optional_block', $hole->kind);
        $this->assertSame([Hole::MISSING, 'return 7;', Hole::MISSING], $hole->observedValues);
        $this->assertTrue($hole->isDegraded(), 'silently dropped member statement must be observable as degradation');
        $missing = array_filter($hole->observedValues, static fn($v) => $v === Hole::MISSING);
        $this->assertCount(2, $missing, 'degrade-without-a-row: the two absence rows are complete evidence, the claim is not');
    }

    public function testAbsentNeverStampedIntoValueHoleAtCollisionPath(): void
    {
        // A subtree hole born at stmts/1 (return 5; vs m();); the short
        // last member has no statement there and its slot content is
        // unrecoverable — the row is an explicit gap (output-018 leg 4).
        // Since output-S27 the gap row and the optional-segment absence
        // row share the one canonical marker; what stays impossible is any
        // printable impostor reaching the data — hence the sentinel pin
        // below, kept as a permanent retirement regression. The short
        // member ranks out of the seed-candidate pool (top 3 by size), so
        // the collision genuinely lands on a non-optional hole.
        $cluster = $this->clusterFor([
            'function s26_h0($x) { k(); m(); }',
            'function s26_h1($x) { k(); return 5; }',
            'function s26_h2($x) { k(); q(); }',
            'function s26_h3($x) { k(); }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $this->assertCount(1, $cluster->holes);
        $hole = $cluster->holes[0];
        $this->assertSame('__P0', $hole->placeholder);
        $this->assertSame('subtree', $hole->kind);
        $this->assertSame(['m();', 'return 5;', 'q();', ''], $hole->observedValues);
        $this->assertNotContains('<absent>', $hole->observedValues, "'<absent>' was retired to the reporters' render projection — the data layer must never mint it, here or anywhere (output-S27)");
        $this->assertTrue($hole->isDegraded());
        $this->assertSame(['__P0' => ['stmts', 1]], $antiUnifier->getLastHolePaths());
    }

    public function testValueHoleCarriesExplicitGapRowForNeverReachedMember(): void
    {
        // output-S26-r1 §MINOR-1, reached by the shape the CURRENT engine
        // actually mints (three probed variants of the review's literal
        // recipe — diverging arg under a short sibling member — all flip
        // the seed-winner to zero-hole posture; premise adjudicated on
        // disk, see reviews/exec/output-S27.impl.md). The MU5 blind spot
        // is back-recording the seed's repr where nothing was observed;
        // this pins the surviving reachable arm of the same loop: the
        // value hole born at stmts/0 for seed-vs-m1 divergence keeps an
        // EXPLICIT '' row — not a seed-repr claim — for m3, the member
        // whose single statement never reaches the divergence, and the
        // hole degrades. A back-record regression turns this row red.
        $cluster = $this->clusterFor([
            'function s27_p0($x) { a(3); b(1); }',
            'function s27_p1($x) { a(1); b(1); }',
            'function s27_p2($x) { a(2); b(1); }',
            'function s27_p3($x) { return 7; }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $hole = null;
        foreach ($cluster->holes as $h) {
            if ($h->placeholder === '__P0' && $h->kind === 'literal') {
                $hole = $h;
            }
        }
        $this->assertNotNull($hole, 'the a-arg divergence must mint a literal hole');
        $this->assertSame(['3', '1', '2', ''], $hole->observedValues, 'never-reached member keeps an explicit gap row, not the seed repr');
        $this->assertTrue($hole->isDegraded(), 'a never-gathered row degrades the hole');
    }

    public function testOptionalHoleRecordsCanonicalAbsenceWithoutDegrading(): void
    {
        // Mirror of the collision pin, output-S27 side: when the hole IS an
        // optional segment, the member that lacks it carries the canonical
        // absence row (Hole::MISSING) recorded WITHOUT degrading — the walk
        // verifiably saw the slot and it holds nothing. The retired
        // printable sentinel now exists only inside reporters' projection.
        $cluster = $this->clusterFor([
            'function s26_i0($x) { k(); }',
            'function s26_i1($x) { k(); m(); }',
            'function s26_i2($x) { k(); return 5; }',
            'function s26_i3($x) { k(); q(); }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $this->assertCount(1, $cluster->holes);
        $hole = $cluster->holes[0];
        $this->assertSame('__O0', $hole->placeholder);
        $this->assertSame('optional_block', $hole->kind);
        $this->assertSame([Hole::MISSING, 'm();', 'return 5;', 'q();'], $hole->observedValues);
        $this->assertFalse($hole->isDegraded(), 'every member was honestly observed at this path');
    }

    public function testSeedRemapSwapRunsUnconditionallyWithPlaceholderRows(): void
    {
        // Seed is the LAST member (index 4). The old isset() guard skipped
        // the remap whenever a short hole list left the seed's counterpart
        // missing, pairing every row beside the wrong member. With density
        // guaranteed, the swap must run and land the seed's rows at index
        // 4 — and pass-aware backfill keeps m1's clean visit faithful
        // ('k(1);'), while the never-honestly-observed members carry the
        // canonical absence row (Hole::MISSING since output-S27).
        $codes = [
            'function s26_m0($x) { k(7); }',
            'function s26_m1($x) { k(1); }',
            'function s26_m2($x) { k(2); }',
            'function s26_m3($x) { y(3); }',
            'function s26_m4($x) { k(1); g(); }',
        ];
        $cluster = $this->clusterFor($codes);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        // Carry-forward invariant (output-014/S25): the winning seed IS the
        // generalized template — here the last member.
        $printer = new Standard();
        $this->assertNotNull($cluster->generalizedAst);
        $this->assertNotNull($cluster->members[4]->ast);
        $this->assertSame(
            trim($printer->prettyPrint([$cluster->members[4]->ast])),
            trim($printer->prettyPrint([$cluster->generalizedAst])),
        );

        $holes = [];
        foreach ($cluster->holes as $h) {
            $holes[] = [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()];
        }
        $this->assertSame([
            ['__O0', 'optional_block', ['', '', '', '', 'g();'],        false],
            ['__O1', 'optional_block', ['', 'k(1);', '', '', 'k(1);'],  true],
        ], $holes);

        // Rows are positionally dense: index i always describes member i —
        // the seed row sits at index 4 exactly where the swap put it.
        $count = count($cluster->members);
        foreach ($cluster->holes as $h) {
            $this->assertCount($count, $h->observedValues, $h->placeholder . ' must stay dense');
        }
    }

    public function testFaithfulDeepHolesKeepOwnValuesAndStayNonDegraded(): void
    {
        // A member that diverges in a SIBLING hole still records its own
        // value in every hole it genuinely visits — the passed-model must
        // not smear gaps or degradation over faithfully observed rows.
        $cluster = $this->clusterFor([
            'function s26_b0($x) { k(7); }',
            'function s26_b1($x) { k(1); }',
            'function s26_b2($x) { y(3); }',
            'function s26_b3($x) { k(2); }',
        ]);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $holes = [];
        foreach ($cluster->holes as $h) {
            $holes[] = [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()];
        }
        $this->assertSame([
            ['__P0', 'literal', ['7', '1', '3', '2'], false],
            ['__P1', 'name',    ['k', 'k', 'y', 'k'], false],
        ], $holes, 'member b2 (y(3)) observes its own value in both holes — no gap, no degradation');
    }

    public function testDivergingConstantFetchMintsOneSubtreeHoleAtTheWholeFetch(): void
    {
        // O-07 (php-dup-finder-output-007): `mark(SOME)` vs `mark(OTHER)`
        // used to mint the hole INSIDE ConstFetch::$name — a path ending at
        // a property typed `Name`. The dry surface published it as a
        // bindable parameter; the apply leg assigned the placeholder
        // Variable into the typed slot and died as a raw, unclassified
        // TypeError. The walk stops at the fetch: one subtree hole, rows
        // still reading the constants' own names (repr of a ConstFetch
        // pretty-prints its name, byte-identically to the retired shape).
        $cluster = $this->clusterFor([
            'function o07_a($x) { mark(SOME); }',
            'function o07_b($x) { mark(OTHER); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $holes = [];
        foreach ($cluster->holes as $h) {
            $holes[] = [$h->placeholder, $h->kind, $h->observedValues];
        }
        $this->assertSame(
            [['__P0', 'subtree', ['SOME', 'OTHER']]],
            $holes,
            'the whole fetch is the hole — a diverging constant never mints inside the typed name slot',
        );

        $this->assertSame(
            ['__P0' => ['stmts', 0, 'expr', 'args', 0, 'value']],
            $cluster->holePaths,
            'the hole path ends at the argument slot — the trailing "name" segment is gone',
        );
    }

    public function testEqualConstantFetchNamesPassAtTheFetchWithoutAPlaceholderHole(): void
    {
        // The lift's pass arm keeps shared structure shared: two members
        // fetching the SAME constant mint no hole (the child key still
        // passes, so backfill witnesses stay honest).
        $cluster = $this->clusterFor([
            'function o07_c($x) { mark(SAME); }',
            'function o07_d($x) { mark(SAME); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $this->assertSame([], $cluster->holes, 'a shared constant is shared structure, not a parameter');
        $this->assertSame([], $cluster->holePaths);
    }

    public function testConstantFetchHoleStaysDenseWhenLaterMembersShareTheSeedConstant(): void
    {
        // Member c walks a path that is already a hole: the holesByPath
        // door observes its own fetch — its row reads 'SOME', not a gap,
        // not the seed repr backfill, and the count never trails.
        $cluster = $this->clusterFor([
            'function o07_e($x) { mark(SOME); }',
            'function o07_f($x) { mark(OTHER); }',
            'function o07_g($x) { mark(SOME); }',
        ]);
        (new AntiUnifier())->unify($cluster);

        $this->assertCount(1, $cluster->holes);
        $this->assertSame(
            ['SOME', 'OTHER', 'SOME'],
            $cluster->holes[0]->observedValues,
            'one row per member, positionally dense — the re-sharing member observes the constant it fetched',
        );
        $this->assertFalse($cluster->holes[0]->isDegraded());
    }

    /**
     * Measured on master BEFORE the carry-forward refactor (output-014
     * rebase): seed pick + hole set as they were BEFORE the carry-forward
     * refactor — pinned so the refactor is proven identity-preserving.
     *
     * @return array<string, array{codes: list<string>, opts: array<string, mixed>, expect: array{seed_matches: list<int>, generalizedAst: string, holes: list<array{0: string, 1: string, 2: list<string>, 3: bool}>, holePaths: array<string, list<int|string>>}, walks: int}>
     */
    public static function preChangeSeedPins(): array
    {
        return [
            'three_notify' => [
                'codes' => [
                    'function notifyHigh($u, $s) { if ($s > 10) { send("admin", $u); } }',
                    'function notifyMid($u, $s) { if ($s > 20) { send("moderator", $u); } }',
                    'function notifyLow($u, $s) { if ($s > 30) { send("editor", $u); } }',
                ],
                'opts' => [],
                'expect' => [
                    'seed_matches' => [
                        0,
                    ],
                    'generalizedAst' => 'function notifyHigh($u, $s)
{
    if ($s > 10) {
        send("admin", $u);
    }
}',
                    'holes' => [
                        [
                            '__P0',
                            'literal',
                            [
                                '10',
                                '20',
                                '30',
                            ],
                            false,
                        ],
                        [
                            '__P1',
                            'literal',
                            [
                                '\'admin\'',
                                '\'moderator\'',
                                '\'editor\'',
                            ],
                            false,
                        ],
                    ],
                    'holePaths' => [
                        '__P0' => [
                            'stmts',
                            0,
                            'cond',
                            'right',
                        ],
                        '__P1' => [
                            'stmts',
                            0,
                            'stmts',
                            0,
                            'expr',
                            'args',
                            0,
                            'value',
                        ],
                    ],
                ],
                'walks' => 3,
            ],
            'three_selection' => [
                'codes' => [
                    'function a($x) { logit($x); return strlen($x); }',
                    'function b($x) { return strlen($x); }',
                    'function c($x) { return strlen($x) + 7; }',
                ],
                'opts' => [],
                'expect' => [
                    'seed_matches' => [
                        1,
                    ],
                    'generalizedAst' => 'function b($x)
{
    return strlen($x);
}',
                    'holes' => [
                        [
                            '__P0',
                            'subtree',
                            [
                                'strlen($x)',
                                'strlen($x)',
                                'strlen($x) + 7',
                            ],
                            false,
                        ],
                    ],
                    'holePaths' => [
                        '__P0' => [
                            'stmts',
                            0,
                            'expr',
                        ],
                    ],
                ],
                'walks' => 3,
            ],
            'three_optional_lcs' => [
                'codes' => [
                    'function long()  { a(); b(); c(); d(); e(); }',
                    'function mid()   { a(); b(); c(); d(); }',
                    'function short() { a(); b(); c(); }',
                ],
                'opts' => [
                    'optionalBlocksEnabled' => true,
                ],
                'expect' => [
                    'seed_matches' => [
                        2,
                    ],
                    'generalizedAst' => 'function short()
{
    a();
    b();
    c();
}',
                    'holes' => [],
                    'holePaths' => [],
                ],
                'walks' => 3,
            ],
            'two_member_pair' => [
                'codes' => [
                    'function long()  { a(); b(); c(); d(); e(); }',
                    'function short() { a(); b(); c(); }',
                ],
                'opts' => [],
                'expect' => [
                    'seed_matches' => [
                        0,
                    ],
                    'generalizedAst' => 'function long()
{
    a();
    b();
    c();
    d();
    e();
}',
                    'holes' => [
                        [
                            '__O0',
                            'optional_block',
                            [
                                'd();',
                                '',
                            ],
                            false,
                        ],
                        [
                            '__O1',
                            'optional_block',
                            [
                                'e();',
                                '',
                            ],
                            false,
                        ],
                    ],
                    'holePaths' => [
                        '__O0' => [
                            'stmts',
                            3,
                        ],
                        '__O1' => [
                            'stmts',
                            4,
                        ],
                    ],
                ],
                'walks' => 1,
            ],
            'three_xor_null' => [
                'codes' => [
                    'function f($x) { return $x + 1; }',
                    'function g($x) { return; }',
                    'function h($x) { return $x + 2; }',
                ],
                'opts' => [],
                'expect' => [
                    'seed_matches' => [
                        0,
                    ],
                    'generalizedAst' => 'function f($x)
{
    return $x + 1;
}',
                    'holes' => [
                        [
                            '__P0',
                            'subtree',
                            [
                                '',
                                '',
                                '$x + 2',
                            ],
                            true,
                        ],
                    ],
                    'holePaths' => [
                        '__P0' => [
                            'stmts',
                            0,
                            'expr',
                        ],
                    ],
                ],
                'walks' => 3,
            ],
            'three_optional_off' => [
                'codes' => [
                    'function long()  { a(); b(); c(); d(); e(); }',
                    'function mid()   { a(); b(); c(); d(); }',
                    'function short() { a(); b(); c(); }',
                ],
                'opts' => [
                    'optionalBlocksEnabled' => false,
                ],
                'expect' => [
                    'seed_matches' => [
                        0,
                    ],
                    'generalizedAst' => 'function long()
{
    a();
    b();
    c();
    d();
    e();
}',
                    'holes' => [
                        [
                            '__P0',
                            'subtree',
                            [
                                '',
                                '',
                                '',
                            ],
                            true,
                        ],
                    ],
                    'holePaths' => [
                        '__P0' => [
                            'stmts',
                        ],
                    ],
                ],
                'walks' => 3,
            ],
            'four_cap_two' => [
                'codes' => [
                    'function long()  { a(); b(); c(); d(); e(); f(); g(); }',
                    'function m1()    { a(); b(); c(); }',
                    'function m2()    { a(); b(); d(); e(); }',
                    'function short() { a(); b(); c(); d(); }',
                ],
                'opts' => [
                    'optionalBlocksEnabled' => true,
                    'optionalBlocksMaxPerCluster' => 2,
                ],
                'expect' => [
                    'seed_matches' => [
                        0,
                    ],
                    'generalizedAst' => 'function long()
{
    a();
    b();
    c();
    d();
    e();
    f();
    g();
}',
                    'holes' => [
                        [
                            '__P0',
                            'subtree',
                            [
                                '',
                                '',
                                '',
                                '',
                            ],
                            true,
                        ],
                    ],
                    'holePaths' => [
                        '__P0' => [
                            'stmts',
                        ],
                    ],
                ],
                'walks' => 3,
            ],
            'three_equal_ties' => [
                'codes' => [
                    'function p($x) { q($x); r(1); }',
                    'function p($x) { q($x); r(2); }',
                    'function p($x) { q($x); r(3); }',
                ],
                'opts' => [],
                'expect' => [
                    'seed_matches' => [
                        0,
                    ],
                    'generalizedAst' => 'function p($x)
{
    q($x);
    r(1);
}',
                    'holes' => [
                        [
                            '__P0',
                            'literal',
                            [
                                '1',
                                '2',
                                '3',
                            ],
                            false,
                        ],
                    ],
                    'holePaths' => [
                        '__P0' => [
                            'stmts',
                            1,
                            'expr',
                            'args',
                            0,
                            'value',
                        ],
                    ],
                ],
                'walks' => 3,
            ],
        ];
    }

    // ── output-S57: member cap — representative routing + counted tail ──

    public function testRepresentativeCountIsTheRoutingLawInOnePlace(): void
    {
        $this->assertSame(0, AntiUnifier::representativeCount(0));
        $this->assertSame(3, AntiUnifier::representativeCount(3));
        $this->assertSame(31, AntiUnifier::representativeCount(31));
        $this->assertSame(32, AntiUnifier::representativeCount(32));
        $this->assertSame(32, AntiUnifier::representativeCount(33));
        $this->assertSame(32, AntiUnifier::representativeCount(100000));
    }

    public function testCappedClusterFeedsRepresentativesButRowsStayDense(): void
    {
        // 40 equal-shape members in a hand-built cluster: member ids are
        // unstamped (''), so the selection law's final tie-break (cluster
        // position) decides — representatives are positions 0..31 and the
        // counted tail is positions 32..39.
        $codes = [];
        for ($i = 0; $i < 40; $i++) {
            $codes[] = sprintf('function guard_%02d($x) { notify($x, %d); }', $i, $i);
        }
        $cluster = $this->clusterFor($codes);

        (new AntiUnifier())->unify($cluster);

        $this->assertNotEmpty($cluster->holes, 'differing int literals must form holes');
        foreach ($cluster->holes as $hole) {
            $this->assertCount(40, $hole->observedValues, 'one row per member — the cap never deletes rows');
            for ($p = 32; $p < 40; $p++) {
                $this->assertSame(Hole::MISSING, $hole->observedValues[$p], "counted-tail position {$p} carries an explicit gap row");
            }
            for ($p = 0; $p < 32; $p++) {
                $this->assertNotSame(Hole::MISSING, $hole->observedValues[$p], "representative position {$p} keeps its observation");
            }
            $this->assertTrue($hole->isDegraded(), 'a routed cluster always carries incomplete evidence');
        }

        // The walked seed is the equal-size winner = walked[0] = cluster
        // position 0, so the mutation template is a representative body.
        $printed = trim((new Standard())->prettyPrint([$cluster->generalizedAst]));
        $this->assertStringContainsString('guard_00', $printed, 'template must come from a representative');
        $this->assertStringContainsString('notify($x, 0)', $printed);
    }

    public function testCappedHolePathsAndRowsStayCoherent(): void
    {
        $codes = [];
        for ($i = 0; $i < 40; $i++) {
            $codes[] = sprintf('function guard_%02d($x) { notify($x, %d); }', $i, $i);
        }
        $cluster = $this->clusterFor($codes);

        (new AntiUnifier())->unify($cluster);

        $this->assertSame(
            array_map(static fn (Hole $h): string => $h->placeholder, $cluster->holes),
            array_keys($cluster->holePaths),
            'every hole has a path and vice versa, in creation order',
        );
        foreach ($cluster->holes as $hole) {
            $this->assertCount(count($cluster->members), $hole->observedValues);
        }
    }

    public function testRepresentativesAreContentRankedNotInsertionOrdered(): void
    {
        // 35 equal-size members carrying a permutation of distinct ids:
        // the law is id-ascending among size ties, so the three DROPPED
        // members are the three LARGEST ids — independent of their
        // (ascending) cluster positions.
        $codes = [];
        $ids = [];
        for ($i = 0; $i < 35; $i++) {
            $codes[] = sprintf('function guard_%02d($x) { notify($x, %d); }', $i, $i);
            $ids[] = sprintf('ID-%02d', (3 * $i) % 35);
        }
        $cluster = $this->clusterFor($codes);
        foreach ($cluster->members as $i => $member) {
            $member->id = $ids[$i];
        }

        (new AntiUnifier())->unify($cluster);

        $ranked = $ids;
        rsort($ranked);
        $droppedIds = array_slice($ranked, 0, 3);
        $droppedPositions = [];
        foreach ($ids as $pos => $id) {
            if (in_array($id, $droppedIds, true)) {
                $droppedPositions[] = $pos;
            }
        }
        $this->assertCount(3, $droppedPositions);
        $this->assertNotEmpty($cluster->holes);
        foreach ($cluster->holes as $hole) {
            $this->assertCount(35, $hole->observedValues);
            foreach ($droppedPositions as $p) {
                $this->assertSame(Hole::MISSING, $hole->observedValues[$p], "member with id {$ids[$p]} is content-ranked out");
            }
            for ($p = 0; $p < 35; $p++) {
                if (!in_array($p, $droppedPositions, true)) {
                    $this->assertNotSame(Hole::MISSING, $hole->observedValues[$p]);
                }
            }
        }
    }

    public function testRepresentativeSelectionIsStableUnderClusterReordering(): void
    {
        $codes = [];
        $ids = [];
        for ($i = 0; $i < 35; $i++) {
            $codes[] = sprintf('function guard_%02d($x) { notify($x, %d); }', $i, $i);
            $ids[] = sprintf('ID-%02d', (3 * $i) % 35);
        }
        $cluster = $this->clusterFor($codes);
        $byId = [];
        foreach ($cluster->members as $i => $member) {
            $member->id = $ids[$i];
            $byId[$ids[$i]] = $member;
        }

        (new AntiUnifier())->unify($cluster);
        $forward = $cluster->holes[0]->observedValues;

        // Same member set, reversed cluster order: routing is a function of
        // content, so each member's ROW VALUE must be identical across runs
        // even though positions moved.
        $reversed = new Cluster('TEST', array_reverse($cluster->members), 1.0, false);
        (new AntiUnifier())->unify($reversed);
        $backward = $reversed->holes[0]->observedValues;

        foreach ($ids as $pos => $id) {
            $revPos = count($ids) - 1 - $pos;
            $this->assertSame($forward[$pos], $backward[$revPos], "member {$id} keeps its row across reordering");
        }
    }

    public function testRoutedClusterWithoutHolesCarriesDegradedCapSentinel(): void
    {
        // 33 byte-identical members: the walks are clean, so the pre-cap
        // path would emit ZERO holes and HoleCoverage would call the
        // cluster fully observed — while 1 member was never observed at all.
        // The routed payload must instead carry the whole-template sentinel.
        $cluster = $this->clusterFor(array_fill(0, 33, 'function twin() { notify(1); }'));

        (new AntiUnifier())->unify($cluster);

        $this->assertCount(1, $cluster->holes, 'exactly one sentinel for a routed zero-hole cluster');
        $sentinel = $cluster->holes[0];
        $this->assertSame(AntiUnifier::CAP_SENTINEL, $sentinel->placeholder);
        $this->assertSame('subtree', $sentinel->kind);
        $this->assertCount(33, $sentinel->observedValues);
        $this->assertSame(array_fill(0, 33, Hole::MISSING), $sentinel->observedValues);
        $this->assertTrue($sentinel->isDegraded());
        $this->assertSame([AntiUnifier::CAP_SENTINEL => []], $cluster->holePaths, 'sentinel path is the template root');
        $this->assertTrue(HoleCoverage::isDegraded($cluster), 'refusal chain must see the routed cluster as degraded');
        $this->assertStringContainsString('notify(1)', trim((new Standard())->prettyPrint([$cluster->generalizedAst])));
    }

    public function testUncappedIdenticalClusterKeepsZeroHolesAndNoSentinel(): void
    {
        $cluster = $this->clusterFor(array_fill(0, 2, 'function twin() { notify(1); }'));

        (new AntiUnifier())->unify($cluster);

        $this->assertSame([], $cluster->holes, 'pre-cap zero-hole payload stays untouched when the cap does not bite');
        $this->assertSame([], $cluster->holePaths);
        $this->assertFalse(HoleCoverage::isDegraded($cluster));
    }

    public function testExactlyCapMembersIsNotRouted(): void
    {
        $codes = [];
        for ($i = 0; $i < AntiUnifier::MAX_UNIFY_MEMBERS; $i++) {
            $codes[] = sprintf('function guard_%02d($x) { notify($x, %d); }', $i, $i);
        }
        $cluster = $this->clusterFor($codes);

        (new AntiUnifier())->unify($cluster);

        $this->assertNotEmpty($cluster->holes);
        foreach ($cluster->holes as $hole) {
            $this->assertCount(32, $hole->observedValues);
            $this->assertFalse($hole->isDegraded(), 'an unrouted dense hole must not claim degraded evidence');
            foreach ($hole->observedValues as $row) {
                $this->assertNotSame(Hole::MISSING, $row, 'no gap rows without routing');
            }
        }
        $this->assertArrayNotHasKey(AntiUnifier::CAP_SENTINEL, $cluster->holePaths);
    }

    public function testRoutedClustersWalkBudgetStaysAtSeedCandidateTrials(): void
    {
        // The cap exists to bound work: routing must not multiply the
        // seed trials (still ≤ SEED_CANDIDATES walks, whatever N is).
        $codes = [];
        for ($i = 0; $i < 100; $i++) {
            $codes[] = sprintf('function guard_%02d($x) { notify($x, %d); }', $i, $i);
        }
        $cluster = $this->clusterFor($codes);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $this->assertLessThanOrEqual(3, $antiUnifier->getLastWalkCount());
        $this->assertGreaterThan(0, $antiUnifier->getLastWalkCount());
    }

    // ── output-S12: template-hash memo, cap pre-check, rolling LCS ───────────
    //
    // Three legs, three pin families. (a) the per-unify template statement-
    // hash memo (counter seam: N members walked against one template build
    // that template's diverging list exactly ONCE); (b) the optional-segment
    // cap refusal moved AHEAD of any hash/LCS spend via a sound floor — the
    // exit shape stays the legacy whole-array subtree hole, and the exact
    // post-alignment check keeps owning every case the floor cannot see;
    // (c) lcsAlignTemplate on two rolling rows + packed backtrace trace +
    // suffix trim, differentially pinned against the verbatim dense oracle
    // below so tie resolution (up-on-tie "first-match") is byte-identical.
    // The alignment oracle used by the differential pin — the pre-output-S12
    // dense implementation, kept VERBATIM on the test side. Production owns
    // only the rolling+trim path; this is the reference it must reproduce,
    // tie behaviour included.
    //
    // @param list<string> $tHashes
    // @param list<string> $mHashes
    // @return array<int, int>
    private static function denseLcsAlignOracle(array $tHashes, array $mHashes): array
    {
        $n = count($tHashes);
        $m = count($mHashes);
        if ($n === 0 || $m === 0) {
            return array_fill(0, $n, -1);
        }
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                if ($tHashes[$i - 1] === $mHashes[$j - 1]) {
                    $dp[$i][$j] = $dp[$i - 1][$j - 1] + 1;
                } else {
                    $dp[$i][$j] = max($dp[$i - 1][$j], $dp[$i][$j - 1]);
                }
            }
        }
        // Backtrace to find the alignment for each template index.
        $matchT = array_fill(0, $n, -1);
        $i = $n; $j = $m;
        while ($i > 0 && $j > 0) {
            if ($tHashes[$i - 1] === $mHashes[$j - 1]) {
                $matchT[$i - 1] = $j - 1;
                $i--; $j--;
            } elseif ($dp[$i - 1][$j] >= $dp[$i][$j - 1]) {
                $i--;
            } else {
                $j--;
            }
        }
        return $matchT;
    }

    /** Invoke the production rolling alignment through reflection (private seam). */
    private function rollingAlign(array $tHashes, array $mHashes): array
    {
        $ref = new \ReflectionMethod(AntiUnifier::class, 'lcsAlignTemplate');
        $aligner = static fn(array $t, array $m): array
            => $ref->invoke(new AntiUnifier(), $t, $m);
        return $aligner($tHashes, $mHashes);
    }

    /** @param list<string> $alpha @return \Generator<list<string>> */
    private static function wordsUpTo(array $alpha, int $maxLen): \Generator
    {
        yield [];
        $frontier = [[]];
        for ($len = 1; $len <= $maxLen; $len++) {
            $next = [];
            foreach ($frontier as $word) {
                foreach ($alpha as $sym) {
                    $grown   = $word;
                    $grown[] = $sym;
                    $next[]  = $grown;
                    yield $grown;
                }
            }
            $frontier = $next;
        }
    }

    public function testRollingLcsAlignReproducesDenseOracleExactly(): void
    {
        // Differential pin (the plan's hardest-trap defence): the rolling
        // two-row + bit-trace + suffix-trim alignment must equal the dense
        // matrix's alignment on EVERY pair, ties included. Exhaustive small
        // alphabets are tie-rich by construction (equal-run alternatives,
        // alternating matches); a seeded random pass adds long-shape drift,
        // and the crafted set pins the wide plan-cited shapes. Fixed seed:
        // mt_srand(20261205).
        $checks    = 0;
        $failures  = 0;
        $firstFail = '';
        $compare   = function (array $t, array $m) use (&$checks, &$failures, &$firstFail): void {
            $checks++;
            $want = self::denseLcsAlignOracle($t, $m);
            $got  = $this->rollingAlign($t, $m);
            if ($want !== $got) {
                $failures++;
                if ($firstFail === '') {
                    $firstFail = json_encode($t) . ' x ' . json_encode($m)
                        . ': dense ' . json_encode($want) . ' rolling ' . json_encode($got);
                }
            }
        };

        foreach ([['A', 'B'], ['A', 'B', 'C'], ['A', 'B', 'C', 'D']] as $alpha) {
            $maxLen = count($alpha) === 2 ? 5 : (count($alpha) === 3 ? 4 : 3);
            foreach (self::wordsUpTo($alpha, $maxLen) as $t) {
                foreach (self::wordsUpTo($alpha, $maxLen) as $m) {
                    $compare($t, $m);
                }
            }
        }

        mt_srand(20261205);
        $alpha5 = ['A', 'B', 'C', 'D', 'E'];
        for ($round = 0; $round < 1200; $round++) {
            $t = [];
            for ($i = 0, $n = mt_rand(0, 12); $i < $n; $i++) {
                $t[] = $alpha5[mt_rand(0, 4)];
            }
            $m = [];
            for ($i = 0, $n = mt_rand(0, 12); $i < $n; $i++) {
                $m[] = $alpha5[mt_rand(0, 4)];
            }
            $compare($t, $m);
        }

        // wide crafted shapes (to 40): full equality, subset, disjoint,
        // single-element, long runs, alternation, and suffix drift — the
        // regions the trim commits plus the regions it must never touch.
        foreach ([1, 2, 3, 8, 20, 40] as $len) {
            $seq = [];
            for ($i = 0; $i < $len; $i++) {
                $seq[] = $alpha5[$i % 5];
            }
            $compare($seq, $seq);                                        // full equality
            $compare($seq, array_slice($seq, 0, max(0, $len - 1)));      // prefix subset
            $compare($seq, array_slice($seq, 1));                        // suffix subset
            $compare(array_fill(0, $len, 'A'), array_fill(0, $len, 'B')); // disjoint
            $compare(array_fill(0, $len, 'A'), array_fill(0, $len, 'A')); // equal-run tie
            $compare(array_fill(0, $len, 'A'), ['A']);                   // single member col
            $compare(['A'], array_fill(0, $len, 'A'));                   // single member row
            $alt = [];
            for ($i = 0; $i < $len; $i++) {
                $alt[] = $i % 2 === 0 ? 'A' : 'B';
            }
            $compare($alt, array_reverse($alt));                         // alternating mirror
            $compare($alt, $alt);                                        // alternating equality
        }

        $this->assertGreaterThanOrEqual(25000, $checks, 'differential census must stay large');
        $this->assertSame(0, $failures, 'rolling vs dense oracle divergence: ' . $firstFail);
    }

    public function testLcsAlignmentEdgeAndTiePinsAreLiteral(): void
    {
        // Plan-named edges, pinned as literals (computed from the old dense
        // tree, independent of the rolling implementation): empty template,
        // empty member, full equality, single-element lists, no-intersection,
        // and the tie families where multiple same-length alignments exist —
        // the dense walk prefers UP (drops the later template row) and takes
        // the RIGHTMOST member slot on a diagonal.
        $this->assertSame([], $this->rollingAlign([], ['A']), 'empty template');
        $this->assertSame([-1], $this->rollingAlign(['A'], []), 'empty member — all -1');
        $this->assertSame([-1, -1], $this->rollingAlign(['A', 'B'], ['C', 'D']), 'empty intersection');
        $this->assertSame([0, 1], $this->rollingAlign(['A', 'B'], ['A', 'B']), 'full equality');
        $this->assertSame([0], $this->rollingAlign(['A'], ['A']), 'single-element equal');
        $this->assertSame([2], $this->rollingAlign(['A'], ['A', 'A', 'A']), 'tie: rightmost member slot');
        $this->assertSame([-1, -1, 0], $this->rollingAlign(['A', 'A', 'A'], ['A']), 'tie: up drops later rows');
        $this->assertSame([-1, 0], $this->rollingAlign(['A', 'A'], ['A']), 'tie: same, shorter');
        $this->assertSame([1, -1], $this->rollingAlign(['A', 'B'], ['B', 'A']), 'same-length alternatives');
        $this->assertSame([1, 2], $this->rollingAlign(['A', 'B'], ['A', 'A', 'B']), 'equal-run re-anchor');
        $this->assertSame([0, 1, 2, 3], $this->rollingAlign(['A', 'B', 'A', 'B'], ['A', 'B', 'A', 'B']), 'alternating equality');
        $this->assertSame([1, 2, 3], $this->rollingAlign(['B', 'A', 'B'], ['A', 'B', 'A', 'B']), 'alternating subset');
        $this->assertSame([1, 2, -1], $this->rollingAlign(['A', 'B', 'C'], ['C', 'A', 'B']), 'rotation');
    }

    public function testLcsAlignTemplateCarriesNoDenseMatrix(): void
    {
        // grep-as-spy structure pin (the :487 bodyOf idiom): the rolling
        // rewrite must own NO (n+1)×(m+1) matrix — the memory the old
        // implementation paid per diverging site (measured +78 MiB on a
        // 2000×2000 pair, see reviews/exec/output-S12.impl.md).
        $file   = (new \ReflectionClass(AntiUnifier::class))->getFileName();
        $this->assertIsString($file);
        $source = (string)file_get_contents($file);
        $ref    = new \ReflectionMethod(AntiUnifier::class, 'lcsAlignTemplate');
        $body   = implode("\n", array_slice(
            explode("\n", $source),
            (int)$ref->getStartLine() - 1,
            (int)$ref->getEndLine() - (int)$ref->getStartLine() + 1,
        ));

        $this->assertStringNotContainsString('$dp = array_fill(0, $n + 1', $body, 'no dense matrix rows');
        $this->assertStringNotContainsString('$dp[$i][$j]', $body, 'no matrix cell indexing');
        $this->assertStringContainsString('array_fill(0, $tm + 1, 0)', $body, 'two rolling rows of width min+1');
        $this->assertSame(2, substr_count($body, 'array_fill(0, $tm + 1, 0)'), 'exactly the $prev/$curr pair');
        $this->assertStringContainsString('$tHashes[$ti] === $mHashes[$mi]', $body, 'greedy common-suffix trim');
    }

    public function testTemplateHashMemoBuildsTemplateListOncePerWalk(): void
    {
        // Leg (a) literal acceptance seam: N members walked against one
        // template ⇒ exactly one template-hash build. Two members, one
        // diverging list site, one walk.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); }',
            'function short() { a(); b(); c(); }',
        ]);

        $antiUnifier = new AntiUnifier(optionalBlocksEnabled: true);
        $antiUnifier->unify($cluster);

        $this->assertSame(1, $antiUnifier->getLastWalkCount());
        $this->assertSame(1, $antiUnifier->getLastTemplateHashBuilds());
    }

    public function testTemplateHashBuildsDoNotScaleWithMemberCount(): void
    {
        // The scaling law: with 8 members and one diverging list shape, the
        // pre-memo code rebuilt the template's hash list once per member per
        // walk (21 visits-worth); the memo holds it to one build per walked
        // template — exactly the seed-trial walk count, never more.
        $codes = [];
        for ($i = 4; $i <= 11; $i++) {
            $stmts = [];
            for ($k = 0; $k < $i; $k++) {
                $stmts[] = "s{$k}();";
            }
            $codes[] = 'function m' . $i . '() { ' . implode(' ', $stmts) . ' }';
        }
        $cluster = $this->clusterFor($codes);

        $antiUnifier = new AntiUnifier();
        $antiUnifier->unify($cluster);

        $walks = $antiUnifier->getLastWalkCount();
        $this->assertSame(3, $walks, 'three seed trials at >=3 members (SEED_CANDIDATES)');
        $this->assertSame($walks, $antiUnifier->getLastTemplateHashBuilds(), 'one build per walked template — independent of member count');
        $optionals = array_values(array_filter(
            $cluster->holes,
            static fn($h) => $h->kind === 'optional_block',
        ));
        $this->assertGreaterThan(0, $optionals, 'alignment really ran (anti-vacuity)');
    }

    public function testTemplateHashMemoWindowIsOneUnify(): void
    {
        // The memo is a per-unify window: the second unify() of the same
        // cluster rebuilds (counter never accumulates across calls, stale
        // spl_object_id keys never survive a window boundary), and the hole
        // output repeats identically.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); }',
            'function short() { a(); b(); c(); }',
        ]);
        $antiUnifier = new AntiUnifier(optionalBlocksEnabled: true);

        $antiUnifier->unify($cluster);
        $firstHoles = array_map(
            static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()],
            $cluster->holes,
        );
        $this->assertSame(1, $antiUnifier->getLastTemplateHashBuilds());

        $antiUnifier->unify($cluster);
        $this->assertSame(1, $antiUnifier->getLastTemplateHashBuilds(), 'window reset — builds are per-unify, not cumulative');

        $secondHoles = array_map(
            static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()],
            $cluster->holes,
        );
        $this->assertSame($firstHoles, $secondHoles, 're-unify is deterministic');
    }

    public function testTemplateHashMemoKeysPerListSite(): void
    {
        // Two diverging statement lists under one walked template are two
        // memo entries — keyed by (template node, sub) — so one template
        // with k list sites pays k builds, never k×members. Hole output is
        // the old tree's (captured from the pre-S12 dense implementation).
        $cluster = $this->clusterFor([
            'function wide() { if ($x) { a(); b(); c(); } if ($y) { p(); q(); r(); } }',
            'function slim() { if ($x) { a(); b(); } if ($y) { p(); q(); } }',
        ]);

        $antiUnifier = new AntiUnifier(optionalBlocksEnabled: true, optionalBlocksMaxPerCluster: 5);
        $antiUnifier->unify($cluster);

        $this->assertSame(1, $antiUnifier->getLastWalkCount());
        $this->assertSame(2, $antiUnifier->getLastTemplateHashBuilds(), 'two list sites, one walked template — two builds');
        $this->assertSame([
            ['__O0', 'optional_block', ['c();', Hole::MISSING], false],
            ['__O1', 'optional_block', ['r();', Hole::MISSING], false],
        ], array_map(
            static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()],
            $cluster->holes,
        ));
        $this->assertSame(['__O0' => ['stmts', 0, 'stmts', 2], '__O1' => ['stmts', 1, 'stmts', 2]], $cluster->holePaths);
    }

    public function testCapPrecheckRefusesWithoutPayingAlignment(): void
    {
        // Leg (b): the 7-vs-2 cap-of-2 storm refuses on the sound floor —
        // at least count(t)-count(m) template positions can never match —
        // BEFORE any hash build or LCS. Proof of the savings: zero template
        // hash builds. Proof of the outcome: the refusal is byte-identical
        // to the disabled-arm's whole-array subtree hole (same exit shape
        // the post-alignment check produced pre-S12).
        $storm = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); f(); g(); }',
            'function short() { a(); b(); }',
        ]);
        $antiUnifier = new AntiUnifier(optionalBlocksEnabled: true, optionalBlocksMaxPerCluster: 2);
        $antiUnifier->unify($storm);

        $this->assertSame(0, $antiUnifier->getLastTemplateHashBuilds(), 'floor refusal precedes every hash build');
        $this->assertSame([
            ['__P0', 'subtree', [Hole::MISSING, Hole::MISSING], true],
        ], array_map(
            static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()],
            $storm->holes,
        ));
        $this->assertSame(['__P0' => ['stmts']], $storm->holePaths);

        $disabled = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); f(); g(); }',
            'function short() { a(); b(); }',
        ]);
        (new AntiUnifier(optionalBlocksEnabled: false))->unify($disabled);
        $this->assertSame(
            array_map(static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()], $disabled->holes),
            array_map(static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()], $storm->holes),
            'cap refusal keeps the legacy whole-array exit shape',
        );
    }

    public function testCapExactCheckStillRefusesWhatTheFloorCannotSee(): void
    {
        // The floor is silent when |t|-|m| underestimates: 5 template stmts
        // vs 4 member stmts share only ONE hash, so the alignment strands
        // four positions and only the exact post-alignment check sees it.
        // The leg must NOT become the sole gate — this pins the retained
        // post-check, and its refusal output stays the identical exit shape
        // (literal captured from the old dense tree).
        $cluster = $this->clusterFor([
            'function p0() { a(); b(); b(); b(); b(); }',
            'function p1() { a(); q(); q(); q(); }',
        ]);

        $antiUnifier = new AntiUnifier(optionalBlocksEnabled: true, optionalBlocksMaxPerCluster: 3);
        $antiUnifier->unify($cluster);

        $this->assertSame(1, $antiUnifier->getLastTemplateHashBuilds(), 'floor stayed silent, alignment ran');
        $this->assertSame([
            ['__P0', 'subtree', [Hole::MISSING, Hole::MISSING], true],
        ], array_map(
            static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()],
            $cluster->holes,
        ));
        $this->assertSame(['__P0' => ['stmts']], $cluster->holePaths);
    }

    public function testDenseTieResolutionSurvivesRollingBacktraceAtClusterLevel(): void
    {
        // End-to-end tie pin: [a,a,b] × [a,b] has two maximal alignments
        // ({0→0,2→1} or {1→0,2→1}); dense takes the second (up-on-tie drops
        // the LATER template row, leaving stmts/0 stranded). The hole path
        // [stmts,0] is the fingerprint — a re-anchored alignment would emit
        // it at [stmts,1] instead. Literal captured from the old dense tree.
        $cluster = $this->clusterFor([
            'function t0() { a(); a(); b(); }',
            'function t1() { a(); b(); }',
        ]);

        $antiUnifier = new AntiUnifier(optionalBlocksEnabled: true, optionalBlocksMaxPerCluster: 3);
        $antiUnifier->unify($cluster);

        $this->assertSame([
            ['__O0', 'optional_block', ['a();', Hole::MISSING], false],
        ], array_map(
            static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()],
            $cluster->holes,
        ));
        $this->assertSame(['__O0' => ['stmts', 0]], $cluster->holePaths);
    }

    public function testOptionalBlockHolePathsShapeUnchangedForConsumers(): void
    {
        // NON-REVERT rider (once-S75/S49): the $holePaths surface the ApplyExtractor
        // and release-seam consumers read must keep the exact pre-S12 shape.
        // Literal captured from the old dense tree for the 5-vs-3 optional
        // family — rows, flags, ids, and paths byte-for-byte.
        $cluster = $this->clusterFor([
            'function long()  { a(); b(); c(); d(); e(); }',
            'function short() { a(); b(); c(); }',
        ]);

        (new AntiUnifier(optionalBlocksEnabled: true))->unify($cluster);

        $this->assertSame([
            ['__O0', 'optional_block', ['d();', Hole::MISSING], false],
            ['__O1', 'optional_block', ['e();', Hole::MISSING], false],
        ], array_map(
            static fn($h) => [$h->placeholder, $h->kind, $h->observedValues, $h->isDegraded()],
            $cluster->holes,
        ));
        $this->assertSame(['__O0' => ['stmts', 3], '__O1' => ['stmts', 4]], $cluster->holePaths);
    }

}

