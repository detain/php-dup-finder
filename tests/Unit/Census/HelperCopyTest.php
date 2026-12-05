<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\HelperCopy;

/**
 * roster-S18 (fixes roster-044) — direct pins for HelperCopy's three
 * constructor guard branches (range span / site accounting / inline
 * arithmetic). Before this file each guard's message stem had ZERO
 * hits across tests/ (HelperAdoptionTest only exercised the guards by
 * omission — every row it built satisfied them). Each disjunct leg of
 * the compound conditions is refused on its own, so no leg can be
 * deleted without one case going unthrown; the positive controls show
 * the equality boundaries (defEnd === defStart, sitesTotal ===
 * defSites, inlineSites === sitesTotal - defSites) are ACCEPTED, so
 * the fences cannot silently grow.
 */
final class HelperCopyTest extends TestCase
{
    /**
     * Valid group shaped exactly like HelperAdoption's canonical build
     * (one site inside a.php:10-12, three copies elsewhere).
     *
     * @param array<string,int> $inlineFiles
     * @param list<string>      $copyLocations
     */
    private static function copy(
        int $defStart = 10,
        int $defEnd = 12,
        int $sitesTotal = 4,
        int $defSites = 1,
        ?int $inlineSites = null,
        array $inlineFiles = ['b.php' => 2, 'c.php' => 1],
        array $copyLocations = ['b.php:7', 'b.php:9', 'c.php:4'],
    ): HelperCopy {
        return new HelperCopy(
            helperLabel: 'Helper::flag',
            defFile: 'a.php',
            defStart: $defStart,
            defEnd: $defEnd,
            helperKind: 'method',
            defStatements: 1,
            patternExact: 'K',
            patternAbstract: 'A',
            nodes: 8,
            rootType: 'Expr_Cond',
            sitesTotal: $sitesTotal,
            defSites: $defSites,
            inlineSites: $inlineSites ?? $sitesTotal - $defSites,
            inlineFiles: $inlineFiles,
            copyLocations: $copyLocations,
        );
    }

    public function testRefusesNonPositiveStartLine(): void
    {
        // `$defStart < 1` leg: line numbers are 1-based; a 0 (or below)
        // start would corrupt every in-span membership test downstream.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('helper body range must be a positive ascending span');
        self::copy(defStart: 0);
    }

    public function testRefusesDescendingRange(): void
    {
        // `$defEnd < $defStart` leg: an inverted span is a parser
        // corruption, not an empty range — it must not pass as trivial.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('helper body range must be a positive ascending span');
        self::copy(defStart: 12, defEnd: 11);
    }

    public function testRefusesDefSitesAboveSitesTotal(): void
    {
        // `$sitesTotal < $defSites` leg: more sites inside the body than
        // in the whole group is impossible accounting.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('site accounting broken for');
        self::copy(sitesTotal: 1, defSites: 2);
    }

    public function testRefusesNegativeDefSites(): void
    {
        // `$defSites < 0` leg: with sitesTotal 0 the first leg is false
        // (0 < -1 never holds), so this case fails on THIS leg alone —
        // deleting `$defSites < 0` would leave it unthrown.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('site accounting broken for');
        self::copy(sitesTotal: 0, defSites: -1);
    }

    public function testRefusesInlineSitesNotEqualTotalMinusDef(): void
    {
        // The third branch is the definitional equation inlineSites ==
        // sitesTotal - defSites; any drift between the two counters is
        // a wire corruption (here 2 !== 4 - 1).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('inline sites must be sites minus def sites');
        self::copy(sitesTotal: 4, defSites: 1, inlineSites: 2);
    }

    public function testAcceptsCanonicalGroupAndZeroCopyBoundary(): void
    {
        // Positive controls: the whole-group-inside-the-body case
        // (defSites === sitesTotal, inlineSites === 0) and the
        // single-line helper (defEnd === defStart) are both LEGAL
        // producer shapes — HelperAdoptionTest's own
        // testPatternExclusiveToHelperBodyIsNotReimplemented territory
        // reached through the constructor directly.
        $zeroCopy = self::copy(sitesTotal: 1, defSites: 1, inlineFiles: [], copyLocations: []);
        self::assertSame(0, $zeroCopy->inlineSites);
        self::assertSame(0, $zeroCopy->inlineFileCount());

        $singleLine = self::copy(defStart: 11, defEnd: 11);
        self::assertSame('Helper::flag', $singleLine->helperLabel);
        self::assertSame(3, $singleLine->inlineSites);
        self::assertSame(2, $singleLine->inlineFileCount());
    }
}
