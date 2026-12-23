<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Refactor;

use PHPUnit\Framework\TestCase;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Refactor\Hole;
use Phpdup\Refactor\ParameterSynthesizer;
use Phpdup\Refactor\SignatureBuilder;
use Phpdup\Semantic\PsalmTypeProvider;
use Phpdup\Util\LineRange;

final class ParameterSynthesizerTest extends TestCase
{
    public function testIntegerLiteralsBecomeIntThreshold(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ['10', '20', '30'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $hole = $cluster->holes[0];
        $this->assertSame('int', $hole->inferredType);
        $this->assertSame('$threshold', $hole->suggestedName);
    }

    public function testStringLiteralsBecomeStringValue(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ["'admin'", "'moderator'", "'editor'"])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('string', $cluster->holes[0]->inferredType);
        $this->assertSame('$value', $cluster->holes[0]->suggestedName);
    }

    public function testFloatLiteralsBecomeFloatThreshold(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ['1.5', '2.5'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('float', $cluster->holes[0]->inferredType);
        $this->assertSame('$threshold', $cluster->holes[0]->suggestedName);
    }

    // ---- output-S28: float repr via var_export (int/float typing honesty) ----

    public function testIntegralFloatRowsClassifyFloatNotInt(): void
    {
        // The shapes AntiUnifier::repr() now emits for Float_ nodes that
        // the old (string) cast rendered as bare ints.
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ['1.0', '2.0'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $hole = $cluster->holes[0];
        $this->assertSame('float', $hole->inferredType);
        $this->assertSame('$threshold', $hole->suggestedName);
    }

    public function testIntAndFloatHolesClassifyDistinctly(): void
    {
        // '1' vs '1.0' is the typing-honesty pair: identical VALUE,
        // distinct type. The cascade must not merge them.
        $cluster = $this->clusterWithHoles([
            new Hole('__P0', 'literal', ['1', '2']),
            new Hole('__P1', 'literal', ['1.0', '2.0']),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('int',   $cluster->holes[0]->inferredType);
        $this->assertSame('float', $cluster->holes[1]->inferredType);
    }

    public function testExponentFloatHoleTypesFloatNotMixed(): void
    {
        // '1.0E+25' is the acceptance shape: the old cascade matched
        // neither ^-?\d+$ nor ^-?\d+\.\d+$ and fell through to 'mixed'.
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ['1.0E+25', '2.0E+25'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $hole = $cluster->holes[0];
        $this->assertSame('float', $hole->inferredType);
        $this->assertSame('$threshold', $hole->suggestedName);
    }

    public function testExponentSpellingsAcrossFormsAllFloat(): void
    {
        // Lowercase-e and negative-magnitude var_export spellings, plus
        // the legacy (string)-cast shapes a pre-025 cached payload may
        // still carry (long precision=17 mantissa, leading-dot form).
        $cluster = $this->clusterWithHoles([
            new Hole('__P0', 'literal', ['1.0E-5', '2.5E+13']),
            new Hole('__P1', 'literal', ['1.0000000000000001E+25', '1.5e-3']),
            new Hole('__P2', 'literal', ['.5', '-.25']),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('float', $cluster->holes[0]->inferredType);
        $this->assertSame('float', $cluster->holes[1]->inferredType);
        $this->assertSame('float', $cluster->holes[2]->inferredType);
    }

    public function testNonFiniteFloatSpellingsTypeFloat(): void
    {
        // var_export(INF) === 'INF', var_export(NAN) === 'NAN'; a 1e309-style
        // literal surfaces in that shape, never as a digit form.
        $cluster = $this->clusterWithHoles([
            new Hole('__P0', 'literal', ['INF', '-INF']),
            new Hole('__P1', 'literal', ['1.0', 'NAN']),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('float', $cluster->holes[0]->inferredType);
        $this->assertSame('float', $cluster->holes[1]->inferredType);
    }

    public function testIntegralFloatVsIntRowsProduceHonestUnion(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'subtree', ['1', '1.0'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('int|float', $cluster->holes[0]->inferredType);
    }

    public function testBoolLiteralsBecomeBool(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ['true', 'false'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('bool', $cluster->holes[0]->inferredType);
    }

    public function testClassLikeIdentifiersBecomeClassString(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'name', ['User', 'Order', 'Product'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('class-string', $cluster->holes[0]->inferredType);
    }

    public function testCallableLikeNamesGetCallableType(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'name', ['validate', 'compile', 'render'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('callable|string', $cluster->holes[0]->inferredType);
    }

    public function testNameCollisionsResolvedWithNumericSuffix(): void
    {
        $cluster = $this->clusterWithHoles([
            new Hole('__P0', 'literal', ['1', '2']),
            new Hole('__P1', 'literal', ['3', '4']),
            new Hole('__P2', 'literal', ['5', '6']),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $names = array_map(static fn(Hole $h) => $h->suggestedName, $cluster->holes);
        $this->assertSame(['$threshold', '$threshold1', '$threshold2'], $names);
    }

    public function testOptionalBlockGetsBoolTypeAndIncludeName(): void
    {
        // output-S27 canonical form: the verified-absence member row is
        // Hole::MISSING (''), no longer the printable sentinel.
        $cluster = $this->clusterWithHoles([
            new Hole('__O0', 'optional_block', ['some_other_logic($here);', Hole::MISSING]),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $hole = $cluster->holes[0];
        $this->assertSame('bool', $hole->inferredType);
        $this->assertSame('$includeSomeOtherLogic', $hole->suggestedName);
    }

    public function testOptionalBlockNameSkipsStopWords(): void
    {
        // First identifier in the segment is "if" — a stop-word. Synthesizer
        // should reach for the next identifier ("doExtraWork") instead.
        $cluster = $this->clusterWithHoles([
            new Hole('__O0', 'optional_block', ['if ($x) doExtraWork();', Hole::MISSING]),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('$includeDoExtraWork', $cluster->holes[0]->suggestedName);
    }

    public function testOptionalBlockNameFallsBackToOptionalBlockWhenNoIdentifier(): void
    {
        // Segment with no identifier-like token at all (just punctuation/numbers).
        $cluster = $this->clusterWithHoles([
            new Hole('__O0', 'optional_block', [Hole::MISSING, '<missing>']),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('$includeOptionalBlock', $cluster->holes[0]->suggestedName);
    }

    public function testOptionalBlockNameConvertsSnakeToCamel(): void
    {
        $cluster = $this->clusterWithHoles([
            new Hole('__O0', 'optional_block', ['some_snake_thing();', Hole::MISSING]),
        ]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('$includeSomeSnakeThing', $cluster->holes[0]->suggestedName);
    }

    public function testMixedIntsAndStringsProduceUnion(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ['1', '2', "'admin'"])]);
        (new ParameterSynthesizer())->synthesize($cluster);
        $this->assertSame('int|string', $cluster->holes[0]->inferredType);
    }

    public function testMixedIntFloatBoolProduceStableOrderedUnion(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ['1', '2.5', 'true'])]);
        (new ParameterSynthesizer())->synthesize($cluster);
        // Stable order: int before float before bool
        $this->assertSame('int|float|bool', $cluster->holes[0]->inferredType);
    }

    public function testUnclassifiableValueFallsBackToMixed(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'subtree', ['$some->call()', '$other'])]);
        (new ParameterSynthesizer())->synthesize($cluster);
        $this->assertSame('mixed', $cluster->holes[0]->inferredType);
    }

    public function testNullAndStringValuesProduceNullableUnion(): void
    {
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ["'foo'", "'bar'", 'null'])]);
        (new ParameterSynthesizer())->synthesize($cluster);
        $this->assertSame('string|null', $cluster->holes[0]->inferredType);
    }

    // ── O-11 (output-016): a subtree hole mixing a class-spelled fetch row
    //    with literal rows can only answer mixed ───────────────────────────

    public function testSubtreeHoleMixingClassSpelledFetchWithLiteralsAnswersMixed(): void
    {
        // The scenC reproduction, verbatim rows: a bareword sitting in an
        // expression slot is a ConstFetch (its VALUE is unknown at scan
        // time), yet it class-spells as a class name (all-caps passes the
        // CLASS_NAME_REGEX). Pre-O-11 the vote answered the string|class-string
        // union and CodeParam's class-string→string merge collapsed it into a
        // lying `string` formal (beta12(string $expr)). Mixed is the honest
        // answer for a literal + bareword mix in a subtree hole.
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'subtree', ["'literal string'", 'SOME_CONST'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('mixed', $cluster->holes[0]->inferredType);
    }

    public function testSubtreeHoleMixingClassSpelledFetchWithIntsAnswersMixed(): void
    {
        // Same arm, numeric neighbour: the mixing partner never matters —
        // the fetch row's value is the unknown, so no union can be honest.
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'subtree', ['7', 'SOME_CONST'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('mixed', $cluster->holes[0]->inferredType);
    }

    public function testSubtreeHoleOfOnlyClassSpelledRowsKeepsClassStringArm(): void
    {
        // Belt against overreach: the new arm sits BELOW the homogeneous
        // class-name leg, so a unanimous subtree hole still answers
        // class-string exactly as the name-kind pin above does.
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'subtree', ['User', 'Order'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('class-string', $cluster->holes[0]->inferredType);
    }

    public function testLiteralHoleMixingClassSpelledRowsKeepsTheUnionContract(): void
    {
        // O-11 scopes the mixed arm to subtree holes (an expression slot with
        // a ConstFetch). A LITERAL-kind hole mixing a quoted string with a
        // class-spelled row keeps the union verdict it always produced —
        // unchanged behaviour pinned at the arm boundary.
        $cluster = $this->clusterWithHoles([new Hole('__P0', 'literal', ["'x'", 'Foo'])]);
        (new ParameterSynthesizer())->synthesize($cluster);

        $this->assertSame('string|class-string', $cluster->holes[0]->inferredType);
    }

    /** @param list<Hole> $holes */
    private function clusterWithHoles(array $holes): Cluster
    {
        $cluster = new Cluster('TEST', [], 1.0, false);
        $cluster->holes = $holes;
        return $cluster;
    }

    // ---- once-S187 (owner ruling 3b): PsalmTypeProvider wired into the
    // hole-type decision point. Both arms pinned: a provider HIT must
    // CHANGE the emitted signature; every form of abstention must leave
    // today's heuristic verdict byte-identical. ----

    public function testProviderHitUpgradesMixedHoleToConcreteType(): void
    {
        $provider = PsalmTypeProvider::fromArray([
            self::psalmIssue('app/Alpha.php', 10, 'string'),
            self::psalmIssue('app/Beta.php', 12, 'string'),
        ]);
        $cluster = $this->memberedCluster();

        (new ParameterSynthesizer($provider))->synthesize($cluster);

        $hole = $cluster->holes[0];
        $this->assertSame('string', $hole->inferredType);
        $this->assertSame('$arg', $hole->suggestedName);
    }

    public function testProviderAbstainKeepsHeuristicVerdict(): void
    {
        // The empty report answers nothing (every site abstains): the
        // identifier rows fall through the whole cascade to 'mixed',
        // exactly as pre-wiring.
        $cluster = $this->memberedCluster();

        (new ParameterSynthesizer(PsalmTypeProvider::fromArray([])))->synthesize($cluster);

        $this->assertSame('mixed', $cluster->holes[0]->inferredType);
        $this->assertSame('$arg', $cluster->holes[0]->suggestedName);
    }

    public function testProviderHitChangesTheEmittedSignatureAbstainDoesNot(): void
    {
        // The acceptance pin: the SAME cluster yields DIFFERENT rendered
        // signatures depending on the provider arm.
        $provider = PsalmTypeProvider::fromArray([
            self::psalmIssue('app/Alpha.php', 10, 'string'),
            self::psalmIssue('app/Beta.php', 12, 'string'),
        ]);

        $hitCluster = $this->memberedCluster();
        (new ParameterSynthesizer($provider))->synthesize($hitCluster);
        (new SignatureBuilder())->buildSignature($hitCluster);

        $abstainCluster = $this->memberedCluster();
        (new ParameterSynthesizer())->synthesize($abstainCluster);
        (new SignatureBuilder())->buildSignature($abstainCluster);

        $this->assertStringContainsString('string $arg', (string) $hitCluster->signature);
        $this->assertStringContainsString('mixed $arg', (string) $abstainCluster->signature);
        $this->assertNotSame($abstainCluster->signature, $hitCluster->signature);
    }

    public function testProviderDisagreementCarriesNoHonestAnswerFallsBack(): void
    {
        // once-S102's agreement law at the hole level: two voting rows
        // answering differently abstain the provider arm; the heuristics
        // decide ('mixed' for these identifier rows).
        $provider = PsalmTypeProvider::fromArray([
            self::psalmIssue('app/Alpha.php', 10, 'string'),
            self::psalmIssue('app/Beta.php', 12, 'int'),
        ]);
        $cluster = $this->memberedCluster();

        (new ParameterSynthesizer($provider))->synthesize($cluster);

        $this->assertSame('mixed', $cluster->holes[0]->inferredType);
    }

    public function testProviderAnswerOfMixedIsAnAbstention(): void
    {
        // The interface contract documents 'mixed' as "no information":
        // it must not clobber a good heuristic verdict.
        $provider = PsalmTypeProvider::fromArray([
            self::psalmIssue('app/Alpha.php', 10, 'mixed'),
            self::psalmIssue('app/Beta.php', 12, 'mixed'),
        ]);
        $cluster = new Cluster('TEST', [
            self::memberBlock('app/Alpha.php', 10),
            self::memberBlock('app/Beta.php', 12),
        ], 1.0, false);
        $cluster->holes = [new Hole('__P0', 'literal', ['10', '20'])];

        (new ParameterSynthesizer($provider))->synthesize($cluster);

        $this->assertSame('int', $cluster->holes[0]->inferredType);
    }

    public function testOptionalBlockHolesAreImmuneToTheProvider(): void
    {
        // A structural presence flag has no typed node; the provider arm
        // sits BELOW the optional_block short-circuit.
        $provider = PsalmTypeProvider::fromArray([
            self::psalmIssue('app/Alpha.php', 10, 'string'),
        ]);
        $cluster = new Cluster('TEST', [
            self::memberBlock('app/Alpha.php', 10),
        ], 1.0, false);
        $cluster->holes = [
            new Hole('__O0', 'optional_block', ['some_other_logic($here);', Hole::MISSING]),
        ];

        (new ParameterSynthesizer($provider))->synthesize($cluster);

        $this->assertSame('bool', $cluster->holes[0]->inferredType);
    }

    public function testMissingRowsNeverVoteOnTheProviderType(): void
    {
        // Row 1 is the canonical absence: its site answers 'int' and must
        // NOT be counted (if it voted, the hole would disagree-abstain to
        // 'mixed'); the two witnessing rows agree on 'string' → provider
        // hit.
        $provider = PsalmTypeProvider::fromArray([
            self::psalmIssue('app/Alpha.php', 10, 'string'),
            self::psalmIssue('app/Beta.php', 12, 'int'),
            self::psalmIssue('app/Gamma.php', 14, 'string'),
        ]);
        $cluster = new Cluster('TEST', [
            self::memberBlock('app/Alpha.php', 10),
            self::memberBlock('app/Beta.php', 12),
            self::memberBlock('app/Gamma.php', 14),
        ], 1.0, false);
        $cluster->holes = [
            new Hole('__P0', 'identifier', ['$userId', Hole::MISSING, '$token']),
        ];

        (new ParameterSynthesizer($provider))->synthesize($cluster);

        $this->assertSame('string', $cluster->holes[0]->inferredType);
    }

    /** @return array<string, int|string> */
    private static function psalmIssue(string $file, int $line, string $type): array
    {
        return [
            'file_path' => $file,
            'line_from' => $line,
            'message'   => "Argument 1 of send expects {$type}, but something provided",
        ];
    }

    private static function memberBlock(string $file, int $start): Block
    {
        return new Block(
            file: $file,
            range: new LineRange($start, $start + 4),
            kind: 'method',
            namespace: null,
            class: null,
            name: 'notify',
            ast: new \PhpParser\Node\Scalar\String_('x'),
        );
    }

    private function memberedCluster(): Cluster
    {
        $cluster = new Cluster('TEST', [
            self::memberBlock('app/Alpha.php', 10),
            self::memberBlock('app/Beta.php', 12),
        ], 1.0, false);
        $cluster->holes = [
            new Hole('__P0', 'identifier', ['$userId', '$token']),
        ];
        return $cluster;
    }
}
