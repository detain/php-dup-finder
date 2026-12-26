<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Util;

use PHPUnit\Framework\TestCase;
use Phpdup\Util\CountPhrase;

/**
 * ui-grammar: the one shared count phrase — singular only at exactly one.
 */
final class CountPhraseTest extends TestCase
{
    public function testZeroIsPlural(): void
    {
        $this->assertSame('0 files', CountPhrase::files(0));
    }

    public function testOneSingularizes(): void
    {
        $this->assertSame('1 file', CountPhrase::files(1));
    }

    public function testTwoAndUpStayPlural(): void
    {
        $this->assertSame('2 files', CountPhrase::files(2));
        $this->assertSame('10 files', CountPhrase::files(10));
    }

    /** once-S21a: the shared pluralizer seam — bare noun agrees at one. */
    public function testNounSingularizesOnlyAtOne(): void
    {
        $this->assertSame('root', CountPhrase::noun(1, 'root'));
        $this->assertSame('roots', CountPhrase::noun(0, 'root'));
        $this->assertSame('roots', CountPhrase::noun(2, 'root'));
        $this->assertSame('roots', CountPhrase::noun(-1, 'root'));
    }

    /** once-S21a: rendered phrases carry the count and the agreed noun. */
    public function testPhraseRendersCountAndNoun(): void
    {
        $this->assertSame('1 cluster', CountPhrase::phrase(1, 'cluster'));
        $this->assertSame('0 clusters', CountPhrase::phrase(0, 'cluster'));
        $this->assertSame('2 clusters', CountPhrase::phrase(2, 'cluster'));
    }

    /** once-S21a: compound nouns inflect on the head (last) word. */
    public function testCompoundNounsInflectOnTheHead(): void
    {
        $this->assertSame('1 duplicated line', CountPhrase::phrase(1, 'duplicated line'));
        $this->assertSame('4 duplicated lines', CountPhrase::phrase(4, 'duplicated line'));
        $this->assertSame('1 changed path', CountPhrase::phrase(1, 'changed path'));
        $this->assertSame('1 new duplicate cluster', CountPhrase::phrase(1, 'new duplicate cluster'));
        $this->assertSame('3 twin file pairs', CountPhrase::phrase(3, 'twin file pair'));
        $this->assertSame('1 mirrored dir', CountPhrase::phrase(1, 'mirrored dir'));
    }

    /** once-S21a: files() is a phrase() convenience — grammar identical. */
    public function testFilesDelegatesToPhrase(): void
    {
        foreach ([0, 1, 2, 99] as $n) {
            $this->assertSame(CountPhrase::phrase($n, 'file'), CountPhrase::files($n));
        }
    }

    /**
     * RIDER-B (E-37 owner-LOW): the irregular-noun clause agrees BOTH noun
     * and verb, singular exactly at one — the shape the regular -s sweep
     * cannot mint ('1 inline copys' / '1 inline copies remain').
     */
    public function testIrregularClauseAgreesNounAndVerb(): void
    {
        $this->assertSame('1 inline copy remains',
            CountPhrase::irregularClause(1, 'inline copy', 'inline copies', 'remain'));
        $this->assertStringNotContainsString('copys',
            CountPhrase::irregularClause(1, 'inline copy', 'inline copies', 'remain'));
        $this->assertSame('0 inline copies remain',
            CountPhrase::irregularClause(0, 'inline copy', 'inline copies', 'remain'));
        $this->assertSame('3 inline copies remain',
            CountPhrase::irregularClause(3, 'inline copy', 'inline copies', 'remain'));
    }
}
