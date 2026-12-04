<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Ir;

use PhpParser\Node;
use Phpdup\Ir\IrLifter;
use Phpdup\Ir\IrNode;
use PHPUnit\Framework\TestCase;

/**
 * engine-S15 (php-dup-finder-engine-017): IrLifter's public entry is a
 * self-defending decoder. A past-budget chain is refused by the
 * ITERATIVE pre-flight against the shared CacheBlob::MAX_DEPTH budget —
 * the \Error catch inside lift() is no longer load-bearing for depth
 * (it could never catch a C-stack crash anyway; hostile chains used to
 * ride on caller convention alone).
 */
final class IrLifterDepthTest extends TestCase
{
    /** Past the measured crash zone (2001 levels serialise, 4001 do not). */
    private const HOSTILE_LEVELS = 4000;

    /** Under the shared budget of 1000 — must stay accepted. */
    private const BUDGET_LEVELS = 900;

    private static function chain(int $levels): Node\Expr\ArrayDimFetch
    {
        $node = new Node\Expr\Variable('v');
        for ($i = 0; $i < $levels; $i++) {
            $node = new Node\Expr\ArrayDimFetch($node, new Node\Scalar\Int_($i));
        }
        return $node;
    }

    public function testLiftRefusesPastBudgetThroughTheGateNotTheErrorCatch(): void
    {
        $lifter = new IrLifter();
        $deep = self::chain(self::HOSTILE_LEVELS);

        // Documented failure value: null, via the refusal seam.
        self::assertNull($lifter->lift($deep));
        self::assertSame(1, $lifter->liftRefusals());

        // The refusal message proves the GATE did the work: only the
        // pre-flight cites the shared budget. A \Error caught by the
        // stack-guard arm would carry engine wording, never this.
        self::assertMatchesRegularExpression(
            '/CacheBlob::MAX_DEPTH/',
            (string) $lifter->lastLiftError(),
            'the \\Error catch must not be the depth gate'
        );

        // Repeated refusals stay observable (same seam as \Error lifts).
        self::assertNull($lifter->lift(self::chain(self::HOSTILE_LEVELS)));
        self::assertSame(2, $lifter->liftRefusals());
    }

    public function testLiftStillWorksUnderBudget(): void
    {
        // Non-vacuity: a 900-deep chain (inside the budget) lifts and
        // touches neither refusal counter.
        $lifter = new IrLifter();
        $ir = $lifter->lift(self::chain(self::BUDGET_LEVELS));
        self::assertInstanceOf(IrNode::class, $ir);
        self::assertSame(0, $lifter->liftRefusals());
        self::assertNull($lifter->lastLiftError());
    }
}
