<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpdup\Util\ControlText;
use Phpdup\Util\Markup;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * once-S62 (php-dup-finder-once-131): the markup choke. Output through a
 * Symfony console sink must be escaped EXACTLY ONCE — never swallowed as
 * formatter markup, never double-escaped (the `&lt;`/residual-`\<` class
 * this step's probe names as CRITICAL).
 */
final class MarkupTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function byteIdentityProvider(): array
    {
        return [
            'innocuous path'      => ['/home/site/vendor/acme/pkg/A.php'],
            'colon ref echo'      => ['phpdup diff-base HEAD~1: 1 changed file(s)'],
            'plain word'          => ['run'],
            'unicode arrow'       => ['phpdup json report → out.json'],
            'empty'               => [''],
            'single open bracket' => ['repo<info>name'],
            'paired tags'         => ['a<info>b</info>c'],
            'unclosed tag'        => ['repo<error>boom'],
            'close only'          => ['x/y'],
            'backslash in path'   => ['Ns\\Class::method'],
        ];
    }

    public function testTrailingBackslashIsPaddedForRestoreAndRoundTripsThroughTheFormatter(): void
    {
        // Symfony's escape() turns a trailing "\" into NUL padding that the
        // formatter restores on the way out — the byte the user named must
        // still print, and no padding may leak into the display.
        $this->assertSame("dir\0", Markup::escape('dir\\'), 'the sentinel pads the trailing backslash');

        foreach ([true, false] as $decorated) {
            $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
            $out->writeln(Markup::escape('dir\\'));
            $this->assertSame('dir\\', rtrim($out->fetch(), "\n"), 'the original byte returns through the sink');
        }
    }

    #[DataProvider('byteIdentityProvider')]
    public function testEscapeIsIdentityForBytesWithoutMarkupCharacters(string $bytes): void
    {
        // Values without `<`/`>`/trailing "\" pass through unchanged: this
        // is what keeps every pre-existing render pin byte-exact.
        if (str_contains($bytes, '<') || str_contains($bytes, '>')) {
            $this->assertNotSame($bytes, Markup::escape($bytes), 'markup bytes must be marked');
            return;
        }
        $this->assertSame($bytes, Markup::escape($bytes));
    }

    public function testProbeStringIsEscapedOnce(): void
    {
        $escaped = Markup::escape('a<info>b</info>c');

        $this->assertSame('a\<info\>b\</info\>c', $escaped, 'the choke adds one backslash per markup byte (both brackets)');
        $this->assertStringNotContainsString('&lt;', $escaped, 'the entities class is never minted here');
        $this->assertStringNotContainsString('\\\\<', $escaped, 'no double-backslash residue before a tag');
    }

    /** @return array<string, array{string}> */
    public static function roundTripProvider(): array
    {
        return [
            'probe pair'       => ['a<info>b</info>c'],
            'probe unclosed'   => ['repo<error>boom'],
            'trailing backslash' => ['dir\\'],
            'nested-looking'   => ['x\<fg=red>y'],
        ];
    }

    #[DataProvider('roundTripProvider')]
    public function testEveryValueRoundTripsThroughDecoratedAndPlainSinks(string $original): void
    {
        foreach ([true, false] as $decorated) {
            $posture = $decorated ? 'decorated' : 'plain';
            $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
            $out->writeln(Markup::escape($original));

            $display = str_replace("\r", '', $out->fetch());
            $this->assertSame(
                $original,
                rtrim($display, "\n"),
                "the sink must print the ORIGINAL bytes exactly once ($posture) — no swallowed tag, no escape residue",
            );
            $this->assertStringNotContainsString("\x1b", $display, "no ANSI steering may start ($posture)");
            $this->assertStringNotContainsString('&lt;', $display, "no entities residue ($posture)");
        }
    }

    public function testDoublePassIsTheForbiddenShapeAndIdentityHoldsForCleanValues(): void
    {
        // escape(escape(x)) is the double-escape class once-131 names: the
        // second application adds nothing visible for already-escaped
        // markup, but the choke contract is that announcers escape EXACTLY
        // ONCE at the sink. Innocuous values escape to themselves, so the
        // identity of the composition is observable for the clean majority.
        $this->assertSame('plain.php', Markup::escape('plain.php'));
        $this->assertSame(
            'plain.php',
            Markup::escape(Markup::escape('plain.php')),
            'for innocuous bytes even an accidental second pass is identity — the round-trip guarantee is about markup bytes',
        );

        $once = Markup::escape('a<info>b</info>c');
        $this->assertStringStartsWith('a\<', $once, 'escaped-once begins with the one-backslash form');
    }

    public function testCompositionOrderIsSubstituteFirstEscapeLast(): void
    {
        // CliReporter::scrub() composes the two once-S15/once-S62 layers.
        // Substitution turns control bytes into one replacement char; the
        // escape layer then protects markup. The reverse order would let a
        // smuggled escape re-open a consumed tag — the fixed order is part
        // of the contract:
        $forged = "a\x1b[31m<info>b</info>c";
        $composed = Markup::escape(ControlText::substitute($forged));

        $out = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: true);
        $out->writeln($composed);
        $display = str_replace("\r", '', $out->fetch());

        $this->assertStringNotContainsString("\x1b", $display, 'control byte was substituted before escaping');
        $this->assertStringContainsString('<info>b</info>c', $display, 'markup survived as literal text AFTER substitution');
        $this->assertStringNotContainsString('&lt;', $display, 'never the entities shape');
    }
}
