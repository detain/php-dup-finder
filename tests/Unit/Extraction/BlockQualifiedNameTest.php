<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Extraction;

use PhpParser\Node\Stmt\Nop;
use Phpdup\Extraction\Block;
use Phpdup\Util\LineRange;
use PHPUnit\Framework\TestCase;

/**
 * engine-011 — Block::qualifiedName must be a PHP-correct qualified
 * name: `\` between namespace and class, `::` only between class and
 * member. The old implode('::') minted `Ns::Class::method`, which is
 * invalid PHP; every display consumer (reporters, refusal messages,
 * drift labels) inherited the broken spelling.
 */
final class BlockQualifiedNameTest extends TestCase
{
    public function testNamespaceClassMemberJoinsWithPhpCorrectSeparators(): void
    {
        self::assertSame('Acme\Widget::doThing', self::qualified('Acme', 'Widget', 'doThing'));
    }

    public function testNamespacedFunctionRidesBackslashNotDoubleColon(): void
    {
        self::assertSame('Acme\helper', self::qualified('Acme', null, 'helper'));
    }

    public function testNamespaceAndClassWithoutMemberHasNoTrailingSeparator(): void
    {
        self::assertSame('Acme\Widget', self::qualified('Acme', 'Widget', null));
    }

    public function testScriptFoldNamespaceOnlyStaysBare(): void
    {
        self::assertSame('Acme', self::qualified('Acme', null, null));
    }

    public function testClassMemberWithoutNamespaceKeepsDoubleColon(): void
    {
        self::assertSame('Widget::doThing', self::qualified(null, 'Widget', 'doThing'));
    }

    public function testBareNamePassesThrough(): void
    {
        self::assertSame('doThing', self::qualified(null, null, 'doThing'));
    }

    public function testFullyAnonymousBlockFallsBackToKind(): void
    {
        self::assertSame('<fragment>', self::qualified(null, null, null, 'fragment'));
    }

    public function testEmptyStringsBehaveLikeNulls(): void
    {
        self::assertSame('Acme\Widget::doThing', self::qualified('Acme', 'Widget', 'doThing'));
        self::assertSame('<script>', self::qualified('', '', '', 'script'));
    }

    private static function qualified(?string $ns, ?string $class, ?string $name, string $kind = 'method'): string
    {
        return (new Block('x.php', new LineRange(1, 2), $kind, $ns, $class, $name, new Nop()))
            ->qualifiedName();
    }
}
