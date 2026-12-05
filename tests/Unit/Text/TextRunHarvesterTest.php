<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PHPUnit\Framework\TestCase;
use Phpdup\Text\LangProfile;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextFileTokens;
use Phpdup\Text\TextRunHarvester;
use Phpdup\Text\TextToken;
use Phpdup\Text\TextTokenizer;

/**
 * Item 7.1: the harvest contract — shared windows seed pairs, LCE
 * extension finds the maximal agreement, floors reject trivia, df-cap
 * skips boilerplate, per-file intervals merge, and the whole thing is
 * deterministic regardless of input order.
 */
final class TextRunHarvesterTest extends TestCase
{
    private function ft(string $name, string $src): TextFileTokens
    {
        $profile = LangProfiles::profileFor($name);
        $this->assertNotNull($profile);
        return new TextFileTokens('/tmp/' . $name, $profile, TextTokenizer::tokenize($src, $profile));
    }

    /** @return array<string, list<string>> file basename → 'start:end' run map */
    private function runMap(array $runs): array
    {
        $out = [];
        foreach ($runs as $r) {
            $out[basename($r->file())][] = $r->start . ':' . $r->end;
        }
        foreach ($out as &$list) {
            sort($list);
        }
        unset($list);
        ksort($out);
        return $out;
    }

    public function testBlankIdenticalTwinsHarvestBothSides(): void
    {
        $a = $this->ft('a.js', <<<'JS'
        alpha one( x1, 'lit1' );
        beta two( x2, 'lit2' );
        gamma three( x3, 'lit3' );
        delta four( x4, 'lit4' );
        JS);
        $b = $this->ft('b.js', <<<'JS'
        zeta one( y1, "lit9" );
        eta two( y2, "lit8" );
        theta three( y3, "lit7" );
        iota four( y4, "lit6" );
        JS);
        $this->assertSame($a->blanked(), $b->blanked(), 'the two sources blank to one stream');

        $runs = (new TextRunHarvester())->harvest([$a, $b]);
        $this->assertCount(2, $runs);
        $map = $this->runMap($runs);
        $this->assertSame(['0:' . count($a->blanked())], $map['a.js'] ?? null);
        $this->assertSame(['0:' . count($b->blanked())], $map['b.js'] ?? null);
    }

    public function testFloorsRejectShortRuns(): void
    {
        // 9 shared tokens (< MIN_RUN_TOKENS) over 1 line.
        $a = $this->ft('a.js', 'one two three four five six seven eight nine;');
        $b = $this->ft('b.js', 'ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen;');
        $this->assertSame([], (new TextRunHarvester())->harvest([$a, $b]));

        // Same token count on one line: token floor passes nowhere…
        // 30 shared tokens but only 1 line (< MIN_RUN_LINES): rejected on the line floor.
        $long = implode(' ', array_fill(0, 30, 'w'));
        $c = $this->ft('c.js', $long);
        $d = $this->ft('d.js', $long);
        $runs = (new TextRunHarvester())->harvest([$c, $d]);
        $this->assertSame([], $runs, 'a single-line agreement is not worth reporting');
    }

    public function testUnrelatedFilesProduceNoRuns(): void
    {
        $a = $this->ft('a.js', "alpha( one );\nbeta( two );\ngamma( three );\ndelta( four );");
        $b = $this->ft('b.js', "x = 1 + 2;\ny = 3 * 4;\nz = 'q';\nreturn x + y + z;");
        $this->assertSame([], (new TextRunHarvester())->harvest([$a, $b]));
    }

    public function testBoilerplateBeyondDfCapNeverSeeds(): void
    {
        $boiler = "if ( state == null ) { return defaults ; }\nif ( state == null ) { return defaults ; }";
        $files = [];
        for ($i = 0; $i <= TextRunHarvester::MAX_DF; $i++) {
            $files[] = $this->ft('b' . $i . '.js', $boiler . "\nuniq" . $i . " = N" . $i . ";");
        }
        $this->assertSame([], (new TextRunHarvester())->harvest($files), 'df > MAX_DF is boilerplate: skipped, not matched');
    }

    public function testOverlappingRunsFromDifferentPairsMergePerFile(): void
    {
        $s1Tokens = array_merge(
            ['(', 'N', '(', 'N', '(', 'N', '(', 'N', '(', 'N'],              // unique-ish opener
            array_fill(0, 30, 'I'),                                           // shared block S1
            array_fill(0, 30, '+'),                                           // shared block S2
            [')', 'N', ')', 'N'],
        );
        $s2Tokens = array_merge(array_fill(0, 30, 'I'), ['@', '@', '@']);
        $s3Tokens = array_merge(['#', '#'], array_fill(0, 30, '+'));

        // Build real sources whose BLANKED streams are the above: idents
        // blank to I, '+' / '@' / '#' stay punct, '(' ')' punct, N numbers.
        $mk = static function (array $blanks): string {
            $src = '';
            $i = 0;
            foreach ($blanks as $want) {
                $piece = match ($want) {
                    'I' => 'w' . $i,
                    'N' => (string) (100 + $i),
                    default => $want,
                };
                $src .= $piece . (($i % 8 === 7) ? "\n" : ' ');
                $i++;
            }
            return $src;
        };
        $a = $this->ft('a.js', $mk($s1Tokens));
        $b = $this->ft('b.js', $mk($s2Tokens));
        $c = $this->ft('c.js', $mk($s3Tokens));

        $runs = (new TextRunHarvester())->harvest([$a, $b, $c]);
        $map = $this->runMap($runs);
        $this->assertSame(['10:70'], $map['a.js'], 'the two pair-runs touch and merge into one maximal interval');
        $this->assertSame(['0:30'], $map['b.js']);
        $this->assertSame(['2:32'], $map['c.js']);
    }

    public function testTwoDisjointTwinRegionsBothEmit(): void
    {
        // r1 M-1 reproduction: one file pair, TWO separated clone regions
        // (an identifier run and a number run) with per-file-unique gaps
        // between them. Keeping only the longest run per pair silently
        // loses the second region — every floor-clearing seed interval
        // must reach the per-file merge (which dedupes on its own).
        $mk = static function (string $gap): string {
            $blanks = array_merge(
                array_fill(0, 30, 'I'),
                array_fill(0, 20, $gap),
                array_fill(0, 30, 'N'),
            );
            $src = '';
            $i   = 0;
            foreach ($blanks as $want) {
                $piece = match ($want) {
                    'I' => 'w' . $i,
                    'N' => (string) (100 + $i),
                    default => $want,
                };
                $src .= $piece . (($i % 8 === 7) ? "\n" : ' ');
                $i++;
            }
            return $src;
        };
        $a = $this->ft('a.js', $mk('*'));
        $b = $this->ft('b.js', $mk('@'));

        $runs = (new TextRunHarvester())->harvest([$a, $b]);
        $map  = $this->runMap($runs);
        $this->assertSame(
            ['a.js' => ['0:30', '50:80'], 'b.js' => ['0:30', '50:80']],
            $map,
            'both twin regions are harvested — the second region is never silently dropped',
        );
    }

    public function testHarvestIsOrderIndependentAndRepeatable(): void
    {
        $src = "alpha one( 'x1' );\nbeta two( 'x2' );\ngamma three( 'x3' );\ndelta four( 'x4' );";
        $alt = "zeta one( 'y1' );\neta two( 'y2' );\ntheta three( 'y3' );\niota four( 'y4' );";
        $a = $this->ft('a.js', $src);
        $b = $this->ft('b.js', $alt);

        $f1 = (new TextRunHarvester())->harvest([$a, $b]);
        $f2 = (new TextRunHarvester())->harvest([$b, $a]);
        $f3 = (new TextRunHarvester())->harvest([$a, $b]);
        $this->assertSame($this->runMap($f1), $this->runMap($f2), 'file order never moves the runs');
        $this->assertSame($this->runMap($f1), $this->runMap($f3), 'repeat harvest is byte-stable');
    }

    public function testSubWindowInputIsHonestlyEmpty(): void
    {
        // The 0-RUNS half of the roster-059 contract; the never-SEEDS half is
        // pinned by the cap-note pair below (run output alone cannot observe
        // pair slots at 2016 of 200,000).
        $a = $this->ft('a.js', 'one two');
        $b = $this->ft('b.js', 'one two');
        $this->assertSame([], (new TextRunHarvester())->harvest([$a, $b]));
    }

    /**
     * roster-S48: 100 buckets x 64 stub files, each bucket sharing ONE stream
     * of blanked punct tokens (punct survives the blanked fold verbatim, and
     * the two bucket-index chars make each bucket's stream — hence its one
     * window key — distinct by construction), plus one genuinely identical
     * twin pair appended behind them. Every stub token is a single-char punct,
     * so no '//' or '/*' sequence is ever formed.
     *
     * @param list<string> $perFile the shared blanked stream (punct tokens)
     * @return list<TextFileTokens>
     */
    private function stubBuckets(array $perFile): array
    {
        $alpha = ['!', '#', '%', '&', '(', ')', '+', ',', '.', ':', ';', '=', '?', '@',
                  '[', ']', '{', '}', '~', '^', '|', '<', '>', '-']; // 24 distinct single puncts
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $tail  = array_slice($perFile, 2);
        $files = [];
        $seen  = [];
        for ($b = 0; $b < 100; $b++) {
            $stream = array_merge([$alpha[intdiv($b, 24)], $alpha[$b % 24]], $tail);
            $this->assertCount(count($perFile), $stream);
            $seen[implode(' ', $stream)] = true; // premise: 100 distinct streams
            $tokens = array_map(
                static fn (string $tok): TextToken => new TextToken(TextToken::KIND_PUNCT, $tok, 1, 0, 1, $tok),
                $stream,
            );
            for ($f = 0; $f < 64; $f++) {
                $files[] = new TextFileTokens('/tmp/s' . $b . '_' . $f . '.js', $profile, $tokens);
            }
        }
        $this->assertCount(100, $seen, 'fixture premise: the 100 bucket streams are distinct');
        $files[] = $this->ft('twin-a.js', "alpha one( 'x1' );\nbeta two( 'x2' );\ngamma three( 'x3' );\ndelta four( 'x4' );");
        $files[] = $this->ft('twin-b.js', "zeta one( 'y1' );\neta two( 'y2' );\ntheta three( 'y3' );\niota four( 'y4' );");
        return $files;
    }

    private const CAP_NOTE = 'token tier: candidate-pair cap 200000 reached; '
        . 'remaining files kept their seed keys but formed no new pairs this run';

    public function testBelowWindowStubsNeverSeedCapNoteStaysSilent(): void
    {
        // Pin 1 (roster-059 eviction proof). 6,400 files of 2 blanked tokens
        // sit below the n=5 window: without the guard every bucket mints ONE
        // EOS-padded key, df=64 slips under MAX_DF, and the pair loop demands
        // 100 x C(64,2) = 201,600 slots — past MAX_PAIRS — so the cap note
        // fires no matter which real pair the eviction starves. The guard
        // skips them BEFORE windows(): zero pad pairs, the budget intact, and
        // the identical twin pair BEHIND the stubs still forms its two runs.
        // Removing the gate reddens exactly the notes() clause; the twin-run
        // clauses hold either way (they pin the fixed, non-evicting direction).
        $harvester = new TextRunHarvester();
        $runs      = $harvester->harvest($this->stubBuckets(['!', '!']));
        $this->assertSame([], $harvester->notes(), 'sub-window pad buckets must never reach the pair-cap budget');
        $this->assertSame(
            ['twin-a.js' => ['0:24'], 'twin-b.js' => ['0:24']],
            $this->runMap($runs),
            'the real pair behind the stubs still forms',
        );
    }

    public function testExactlyWindowFilesStillSeedCapNoteProvesIt(): void
    {
        // Pin 2 (never over-guard the boundary). 6,400 files of EXACTLY n=5
        // blanked tokens are one full unpadded window: the strict '<' lets
        // them seed, and the same 201,600-slot demand that Pin 1 forbids is
        // precisely what proves it — the cap note MUST fire. A `<=` slip would
        // skip them (1 pair left, silent notes()) and redden this pin. Whether
        // the twin then survives the eviction is xxh64 digest-order luck, so
        // the runs are not asserted here — the note is the pair-slot census.
        $harvester = new TextRunHarvester();
        $harvester->harvest($this->stubBuckets(['!', '#', '%', '&', '(']));
        $this->assertSame([self::CAP_NOTE], $harvester->notes());
    }

    public function testEmptyFileNeverSeedsAmongExactWindowStubs(): void
    {
        // The empty file's all-EOS pad key sat at df=1 even in the old census —
        // it never paired with anything — but it is below-window, so the guard
        // binds on it. A 64-file EXACT-window bucket (count === n, not skipped)
        // beside it still seeds its one real key (2016 pairs, under the cap so
        // no note) and the harvest stays a clean empty run with no eviction:
        // the strict '<' decision is what keeps the exact crowd seeding while
        // the empty file contributes nothing.
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile);
        $files   = [];
        $tokens  = array_map(
            static fn (string $tok): TextToken => new TextToken(TextToken::KIND_PUNCT, $tok, 1, 0, 1, $tok),
            ['!', '#', '%', '&', '('],
        );
        for ($f = 0; $f < 64; $f++) {
            $files[] = new TextFileTokens('/tmp/e' . $f . '.js', $profile, $tokens);
        }
        $files[] = new TextFileTokens('/tmp/empty.js', $profile, []);
        $harvester = new TextRunHarvester();
        $this->assertSame([], $harvester->harvest($files));
        $this->assertSame([], $harvester->notes(), 'the exact-window bucket seeds without eviction; the empty pad file never does');
    }

    public function testConstructorRefusesWindowWidthBelowTwo(): void
    {
        // roster-S47: the int<2, max> declaration is enforced at the door —
        // a 1-token window is the empty-key degeneracy, not a window. The
        // refusal text is static by the same law as the sibling mint
        // NgramFingerprint::windows(): @param int<2, max> narrows the
        // rejected branch to `never`, so no analysable interpolation.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid TextRunHarvester n (expected int<2, max>)');
        new TextRunHarvester(1);
    }

    public function testConstructorAcceptsWindowWidthAtBoundaryTwo(): void
    {
        // Boundary exactness: the refusal binds at n === 1 only; the legal
        // floor n === 2 must construct and run (a `$n <= 2` slip reddens here).
        $this->assertSame([], (new TextRunHarvester(2))->harvest([]));
    }
}
