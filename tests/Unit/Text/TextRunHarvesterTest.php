<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PHPUnit\Framework\TestCase;
use Phpdup\Text\LangProfile;
use Phpdup\Text\LangProfiles;
use Phpdup\Text\TextFileTokens;
use Phpdup\Text\TextRun;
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

    /** roster-S52 note builders (pair-cap dialect, one aggregate line per channel) */
    private function dfSpreadNote(int $keys): string
    {
        return sprintf(
            'token tier: df spread cap %d applied to %d window key%s; their pairs formed from an evenly-spaced file subsample (a boilerplate family cannot monopolise the pair budget)',
            TextRunHarvester::MAX_SEED_FILES_PER_KEY,
            $keys,
            $keys === 1 ? '' : 's',
        );
    }

    private function seedSpreadNote(int $pairs): string
    {
        return sprintf(
            'token tier: seed spread cap %d applied to %d candidate pair%s; seeds sampled evenly-spaced from larger shared-key sets',
            TextRunHarvester::MAX_SEEDS_PER_PAIR,
            $pairs,
            $pairs === 1 ? '' : 's',
        );
    }

    private function workNote(int $budget, int $pairs): string
    {
        return sprintf(
            'token tier: extension-comparison budget %d exhausted; %d candidate pair%s stopped extending, agreements past their sampled anchors were not harvested this run',
            $budget,
            $pairs,
            $pairs === 1 ? '' : 's',
        );
    }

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

    public function testExactlyWindowFilesStillSeedSpreadNoteProvesIt(): void
    {
        // Pin 2 (never over-guard the boundary), roster-S52 form. 6,400 files
        // of EXACTLY n=5 blanked tokens are one full unpadded window: the
        // strict '<' lets them seed, and seeding is precisely what the df
        // spread note proves — every bucket key survives the df screen at
        // df=64, lands in the spread band (> 40), and subsamples. A `<=`
        // slip would skip the files (zero keys, zero notes) and redden this
        // pin just as the old cap-note version did. What changed with S52:
        // the 201,600-slot demand Pin 2 used to observe is GONE — 100 x
        // C(40,2) = 78,000 pairs sit far under MAX_PAIRS, so the cap note
        // stays silent and the identical twin pair BEHIND the crowd forms
        // its runs unconditionally: that is acceptance-1's "one boilerplate
        // family cannot monopolise MAX_PAIRS", observable end to end.
        $harvester = new TextRunHarvester();
        $runs      = $harvester->harvest($this->stubBuckets(['!', '#', '%', '&', '(']));
        $this->assertSame([$this->dfSpreadNote(100)], $harvester->notes());
        $this->assertSame(
            ['twin-a.js' => ['0:24'], 'twin-b.js' => ['0:24']],
            $this->runMap($runs),
            'the real pair behind a 100-family df=64 crowd is never evicted anymore',
        );
    }

    public function testEmptyFileNeverSeedsAmongExactWindowStubs(): void
    {
        // The empty file's all-EOS pad key sat at df=1 even in the old census —
        // it never paired with anything — but it is below-window, so the guard
        // binds on it. A 64-file EXACT-window bucket (count === n, not skipped)
        // beside it still seeds its one real key — and SEEDING is now visible
        // two ways at once: 780 spread-cap pairs (was 2,016 exhaustive) stay
        // far under MAX_PAIRS so no eviction, and the single key crosses the
        // df spread cap, so exactly one subsample note rides out (roster-S52:
        // the note census proves the crowd seeded); the harvest still emits
        // zero runs (5-token agreements never clear the floors). The strict
        // '<' decision is what keeps the exact crowd seeding while the empty
        // file contributes nothing — a `<=` slip silences the note and reddens
        // this pin exactly as before.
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
        $this->assertSame([$this->dfSpreadNote(1)], $harvester->notes(), 'the exact-window bucket seeds (its df spread disclosed) without eviction; the empty pad file never does');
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

    /**
     * roster-S49 seam: sample() is private (only extendPair calls it, at
     * MAX_SEEDS_PER_PAIR); reflection drives the map directly so the pins
     * below are a census of the sampler, not of a whole harvest — the
     * repo's private-seam idiom (cf. ExternalSortTest, FileWatcherTest).
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private function sampleSeeds(array $keys, int $cap): array
    {
        $seam = new \ReflectionMethod(TextRunHarvester::class, 'sample');
        return $seam->invoke(new TextRunHarvester(), $keys, $cap);
    }

    /** @return list<string> position-addressable keys: value re-derives index */
    private function keyedRange(int $c): array
    {
        $keys = [];
        for ($i = 0; $i < $c; $i++) {
            $keys[] = sprintf('k%05d', $i);
        }
        return $keys;
    }

    public function testCapPlusOneBandNeverExceedsCap(): void
    {
        // roster-S49 (fixes roster-056), the finding's own probe cells.
        // Measured at HEAD 62e0f39 BEFORE the fix: c=41, 78, 80 and 120 each
        // returned 41 entries at cap=40 — the old intdiv($c-1,$cap-1) step
        // truncated to 1 across the cap < c <= 2*cap-1 band, the loop filled
        // indices 0..cap-1, and the unconditional endpoint push appended
        // index c-1 as entry cap+1 (c=79 deduped to 40 only by coincidence,
        // step 2 landing the endpoint on an occupied index). Reverting the
        // endpoint map reddens every assertCount here.
        $cap = TextRunHarvester::MAX_SEEDS_PER_PAIR;
        foreach ([41, 78, 80, 120] as $c) {
            $keys  = $this->keyedRange($c);
            $seeds = $this->sampleSeeds($keys, $cap);
            $this->assertLessThanOrEqual($cap, count($seeds), "c={$c}: at most cap");
            $this->assertCount($cap, $seeds, "c={$c}: exactly cap once c > cap");
            $this->assertSame($keys[0], $seeds[0], "c={$c}: first included");
            $this->assertSame($keys[$c - 1], $seeds[$cap - 1], "c={$c}: last included");
        }
    }

    public function testBoundaryMatrixExactEntryCounts(): void
    {
        // Acceptance-1 boundary doors: count === min(c, cap) at c in {cap-1,
        // cap, cap+1, 2*cap, 2*cap+1}. The old map over-ran past the named
        // band too — at HEAD 62e0f39 c=159/160/161/240 each returned 41
        // (step 4 never divides the endpoint in), so the two 2*cap cells are
        // as load-bearing as cap+1. The c <= cap early-return stays
        // exhaustive: below and on the cap the whole list rides through.
        $cap      = TextRunHarvester::MAX_SEEDS_PER_PAIR;
        $expected = [$cap - 1 => $cap - 1, $cap => $cap, $cap + 1 => $cap, 2 * $cap => $cap, 2 * $cap + 1 => $cap];
        foreach ($expected as $c => $want) {
            $keys  = $this->keyedRange($c);
            $seeds = $this->sampleSeeds($keys, $cap);
            $this->assertLessThanOrEqual($cap, count($seeds), "c={$c}: at most cap");
            $this->assertCount($want, $seeds, "c={$c}: exact count");
            $this->assertSame($keys[0], $seeds[0], "c={$c}: first");
            $this->assertSame($keys[$c - 1], $seeds[count($seeds) - 1], "c={$c}: last");
            if ($c <= $cap) {
                $this->assertSame($keys, $seeds, "c={$c}: at-or-below cap is exhaustive");
            }
        }
    }

    public function testEndpointMapIsFloorNotRound(): void
    {
        // Exact index census at cap=4: a floor-vs-round slip keeps every
        // COUNT pin green (round also emits 4 distinct indices) and reddens
        // only these positions — e.g. c=5: floor(2*4/3)=2 takes index 2
        // where round(2.67)=3 would take index 3; c=8/c=9 diverge at k=2/k=1.
        // (c=7 is the even-step cell where floor === round — kept to show
        // the map is exact, not shifted, at the divisible case.)
        $cases = [
            5 => [0, 1, 2, 4], // cap+1
            6 => [0, 1, 3, 5],
            7 => [0, 2, 4, 6], // 2*cap-1
            8 => [0, 2, 4, 7], // 2*cap
            9 => [0, 2, 5, 8], // 2*cap+1
        ];
        foreach ($cases as $c => $idx) {
            $keys  = $this->keyedRange($c);
            $seeds = $this->sampleSeeds($keys, 4);
            $this->assertSame(
                array_map(static fn (int $i): string => $keys[$i], $idx),
                $seeds,
                "c={$c}: exact floor-map positions",
            );
        }
    }

    public function testSampleSpreadMonotonicWithBoundedGaps(): void
    {
        // Spread, never clump: chosen indices strictly increase (the ksort
        // retired because a strictly increasing map already emits sorted
        // positions — this is that pin) and no gap exceeds
        // ceil((c-1)/(cap-1)). The old map cleared the c=79 count pin yet
        // clumped badly: at c=78 its indices ran 0..39 then jumped to 77,
        // max gap 38 against a bound of 2.
        $cap = TextRunHarvester::MAX_SEEDS_PER_PAIR;
        foreach ([41, 78, 79, 80, 120, 160, 161, 240] as $c) {
            $seeds = $this->sampleSeeds($this->keyedRange($c), $cap);
            $prev  = -1;
            $gap   = 0;
            foreach ($seeds as $seed) {
                $idx = (int) substr($seed, 1);
                $this->assertGreaterThan($prev, $idx, "c={$c}: indices strictly increasing");
                $gap  = max($gap, $idx - $prev);
                $prev = $idx;
            }
            $this->assertLessThanOrEqual(
                intdiv($c - 2, $cap - 1) + 1,
                $gap,
                "c={$c}: spread bound ceil((c-1)/(cap-1))",
            );
        }
    }

    public function testSampleDeterministicAndPositionOrdered(): void
    {
        // Notes acceptance: S50/S52 lean on sample() staying order-stable
        // given the sorted key list. Same input twice => identical sequence;
        // and the sequence follows INPUT POSITION, not value order — a
        // lexicographically unsorted fixture ('p9' sorts AFTER 'p10') makes a
        // value-reordering refactor observable right here, where every other
        // pin uses padded keys the two orders cannot tell apart.
        $keys  = ['p9', 'p10', 'p11', 'p12', 'p13'];
        $first = $this->sampleSeeds($keys, 4);
        $this->assertSame($first, $this->sampleSeeds($keys, 4), 'same input twice, identical sequence');
        $this->assertSame(['p9', 'p10', 'p11', 'p13'], $first, 'positional map, input order preserved');
    }

    /**
     * roster-S50 (fixes roster-055). @param list<string> $blanks
     * One token per line-8 column, the probe's geometry: lines() floors stay
     * honest without a re-tokenizer.
     *
     * @return list<TextToken>
     */
    private function positionedTokens(array $blanks): array
    {
        $out = [];
        foreach ($blanks as $i => $b) {
            $out[] = new TextToken(TextToken::KIND_PUNCT, $b, intdiv($i, 8) + 1, 0, 0, $b);
        }
        return $out;
    }

    /**
     * The budget-bite fixture. The '!!!!!' window rides 90 positions of
     * /tmp/a.js (26 in its head clone + 64 junk-blob heads) and 89 positions
     * of /tmp/b.js (63 blob heads + 26 in the tail clone); every other window
     * carries a globally-unique filler, so it is the pair's single seed key.
     * The cross-product is 90x89 = 8,010 aligned visits against
     * MAX_POSITION_MATCHES = 64: head-to-head clone alignment is the 64th
     * visit with a.js sweeping outer and the 5,671st with b.js outer.
     * Measured pre-fix at tip 0dff592: harvest([a,b]) found 'a.js:0-30
     * b.js:1513-1543' with notes(), harvest([b,a]) returned runs=[] AND
     * notes=[] — the swap silently dropped the run through the budget.
     *
     * @return array{0: TextFileTokens, 1: TextFileTokens} a.js first (path rank order)
     */
    private function budgetBiteFixtures(): array
    {
        $fx       = 0;
        $filler   = static function () use (&$fx): string { return 'f' . (++$fx); };
        $blob     = static function () use ($filler): array {
            $b = array_fill(0, 5, '!');
            for ($t = 0; $t < 19; $t++) { $b[] = $filler(); }
            return $b;
        };
        $a = array_fill(0, 30, '!');
        $a[] = 'ga';
        for ($k = 0; $k < 64; $k++) { $a = array_merge($a, $blob()); }
        $b = [];
        for ($k = 0; $k < 63; $k++) { $b = array_merge($b, $blob()); }
        $b[] = 'gb';
        $b = array_merge($b, array_fill(0, 30, '!'));

        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        return [
            new TextFileTokens('/tmp/a.js', $profile, $this->positionedTokens($a)),
            new TextFileTokens('/tmp/b.js', $profile, $this->positionedTokens($b)),
        ];
    }

    /**
     * Order-bearing run rows (basename:start-end) — unlike runMap() these
     * keep emission order, which is half of what the content-stable rank
     * fixes.
     *
     * @param list<TextRun> $runs
     * @return list<string>
     */
    private function runRows(array $runs): array
    {
        return array_map(
            static fn (TextRun $r): string => basename($r->file()) . ':' . $r->start . '-' . $r->end,
            $runs,
        );
    }

    private const BUDGET_NOTE = 'token tier: position budget 64 exhausted on 1 seed sweep; '
        . 'aligned positions past the budget were not compared this run';

    public function testPositionBudgetSweepIsContentRankedAndDisclosed(): void
    {
        [$a, $b] = $this->budgetBiteFixtures();

        $h1  = new TextRunHarvester();
        $fwd = $h1->harvest([$a, $b]);
        $h2  = new TextRunHarvester();
        $rev = $h2->harvest([$b, $a]);

        $this->assertNotSame([], $fwd, 'fixture premise: the clone clears the floors and is found');
        $this->assertSame(['a.js' => ['0:30'], 'b.js' => ['1513:1543']], $this->runMap($fwd));
        // Acceptance-2, content-stable leg: the swap reproduces the FULL
        // ordered row list — the file rank fixes which side sweeps the
        // position cross-product, so even run EMISSION order is by content.
        // Reverting the rank loop to input-index insertion reddens this
        // assert exactly as the finding's pre-fix probe measured (rev lost
        // the run at 0dff592).
        $this->assertSame(
            $this->runRows($fwd),
            $this->runRows($rev),
            'swapped input changes nothing — not the pair set, not the runs, not their order',
        );
        // The truncation is disclosed (acceptance-1): one aggregate line,
        // identical in both orders. Dropping the emit reddens these two;
        // a continue-2 slip in the trip counts 90 dead re-trips and reddens
        // the exact-string compare (the sweep, not the visit, is the unit).
        $this->assertSame([self::BUDGET_NOTE], $h1->notes());
        $this->assertSame([self::BUDGET_NOTE], $h2->notes());
    }

    public function testPositionBudgetHarvestRepeatsIdentically(): void
    {
        // Acceptance-2 second half: for a FIXED list the harvest is a
        // repeatable function — pair sets, rows and notes byte-stable.
        [$a, $b] = $this->budgetBiteFixtures();
        $h       = new TextRunHarvester();
        $rows    = $this->runRows($h->harvest([$a, $b]));
        $notes   = $h->notes();
        $this->assertNotSame([], $rows);
        for ($i = 0; $i < 2; $i++) {
            $r = new TextRunHarvester();
            $this->assertSame($rows, $this->runRows($r->harvest([$a, $b])), 'repeat harvest: identical rows');
            $this->assertSame($notes, $r->notes(), 'repeat harvest: identical note story');
        }
    }

    /**
     * roster-S51 fixture: $n identical files, each a 40-token blanked stream
     * cycling 8 times through five punct tokens (punct survives the blanked
     * fold verbatim, so every file's window-digest multiset is the same
     * 36 incidences over 5 distinct keys, 7–8 occurrences each). True df is
     * exactly $n — ONE per file per key — while an incidence-counted df (the
     * mutant this pin reddens) lands near 7·$n.
     *
     * @return list<TextFileTokens>
     */
    private function dfCrowd(int $n): array
    {
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $tokens = $this->positionedTokens(array_merge(...array_fill(0, 8, ['!', '%', '(', ')', '#'])));
        $files  = [];
        for ($i = 0; $i < $n; $i++) {
            $files[] = new TextFileTokens('/tmp/d' . $i . '.js', $profile, $tokens);
        }
        return $files;
    }

    public function testDfCountsFilesNotIncidences(): void
    {
        // roster-S51 (fixes roster-066), roster-S52 form: the construction-site
        // guard `if (!isset($pos[$fi][$key])) $df[$key] = ... + 1` replaces the
        // retired $seen table's per-(file, key) census. A 64-file crowd sits
        // EXACTLY on the MAX_DF ceiling: counted per file every key survives
        // (df = 64 ≤ MAX_DF) and harvests the full 0:40 agreement. What S52
        // changed is WHO pairs: df=64 is above the SPREAD cap, so the crowd
        // pairs from the evenly-spaced 40-file subsample — the mutant test is
        // untouched (drop the !isset arm, df inflates to ~448 per key, the
        // whole crowd screens as boilerplate and the count reddens to 0, not
        // to some smaller spread-shaped number), and the endpoint-rank files
        // ride every subsample by the S49 map, so d0.js/d9.js pairing is
        // censused right here. The 24 files outside the subsample pairing
        // with nobody is the subsample's disclosed cost — the note must say
        // so, exactly once per channel (5 keys above the cap, no pair needs a
        // seed subsample at 5 shared keys ≤ 40, the pair-cap budget never
        // moves at 5 × C(40,2) = 3,900).
        $harvester = new TextRunHarvester();
        $runs      = $harvester->harvest($this->dfCrowd(self::MAX_DF_FILES));
        $map       = $this->runMap($runs);
        $this->assertCount(TextRunHarvester::MAX_SEED_FILES_PER_KEY, $map, 'df == MAX_DF survives the ceiling and pairs from the 40-file spread subsample');
        foreach ($map as $name => $list) {
            $this->assertSame(['0:40'], $list, "{$name}: the whole agreement is harvested");
        }
        $this->assertArrayHasKey('d0.js', $map, 'rank-first file rides every spread subsample');
        $this->assertArrayHasKey('d9.js', $map, 'rank-last file rides every spread subsample (lexicographic d9 is the ceiling rank)');
        $this->assertSame([$this->dfSpreadNote(5)], $harvester->notes());

        // Ceiling boundary beside it: df = MAX_DF + 1 files is boilerplate,
        // screened at construction — zero survivors, zero pairs, zero runs.
        // (The mutant screens this crowd too; it is the exactness witness
        // for the df value the pin above counts, not a second reddener.)
        $h2 = new TextRunHarvester();
        $this->assertSame([], $h2->harvest($this->dfCrowd(self::MAX_DF_FILES + 1)), 'one file past the cap is boilerplate by df, not by incidence mass');
        $this->assertSame([], $h2->notes());
    }

    private const MAX_DF_FILES = 64; // === TextRunHarvester::MAX_DF, fixture premise below

    public function testDictionaryCrowdMatchesMaxDfCeiling(): void
    {
        // Vacuity guard for dfCrowd(): the fixture's per-key occurrence
        // counts (class '!' at 8, others at 7) sit right under the budget
        // ceiling — 8×8 = 64 = MAX_POSITION_MATCHES visits per sweep — and
        // the crowd test depends on the ceiling constant being what the
        // geometry assumes. A MAX_DF or budget edit moves this pin first.
        $this->assertSame(self::MAX_DF_FILES, TextRunHarvester::MAX_DF);
        $this->assertLessThanOrEqual(TextRunHarvester::MAX_POSITION_MATCHES, 8 * 8, 'fixture premise: sweeps stay whole');
        $incidences = 0;
        foreach ($this->dfCrowd(1) as $ft) {
            $incidences += count(\Phpdup\Fingerprint\NgramFingerprint::windows($ft->blanked(), 5));
        }
        $this->assertSame(36, $incidences, 'fixture premise: 40 tokens mint 36 width-5 windows');
    }

    public function testWindowDigestsInternThroughOneDictionary(): void
    {
        // roster-S51: harvest-wide digest interning. The private-seam
        // reflection idiom (cf. sample() above) reads the harvester's
        // dictionary host. The census: exactly one dictionary slot per
        // DISTINCT window digest across the whole corpus — incidences reuse
        // the canonical string, they do not allocate. The expected distinct
        // set is re-derived through the public windows() door itself (the
        // one-formula law: same algebra, no fixture dialect), and gramId()
        // proves the raw digest bytes find the interned slot they were
        // content-equal to. A repeat harvest re-interns and never grows:
        // stable keys across harvests on one instance.
        $harvester = new TextRunHarvester();
        $crowd     = $this->dfCrowd(16);
        $harvester->harvest($crowd);

        $dict = (new \ReflectionProperty(TextRunHarvester::class, 'digests'))->getValue($harvester);
        $this->assertInstanceOf(\Phpdup\Fingerprint\NgramFingerprint::class, $dict);

        $distinct   = [];
        $incidences = 0;
        foreach ($crowd as $ft) {
            foreach (\Phpdup\Fingerprint\NgramFingerprint::windows($ft->blanked(), 5) as $key) {
                $distinct[$key] = true;
                $incidences++;
            }
        }
        $this->assertGreaterThan(count($distinct), $incidences, 'fixture premise: incidences outnumber distinct digests (the census can bind)');
        $this->assertSame(count($distinct), $dict->dictionarySize(), 'the dictionary grew per incidence, not per distinct digest');
        foreach (array_keys($distinct) as $raw) {
            $this->assertNotNull($dict->gramId($raw), "raw digest {$raw} does not resolve into the interned dictionary");
        }

        $harvester->harvest($crowd);
        $this->assertSame(count($distinct), $dict->dictionarySize(), 'repeat harvest re-interns stable keys, never grows the dictionary');
    }

    // ------------------------------------------------------------------
    // roster-S52 (fixes roster-065): spread seeding, the seen-anchor set,
    // and the harvest work budget.
    // ------------------------------------------------------------------

    public function testConstructorRefusesWorkBudgetBelowOne(): void
    {
        // roster-S52 door: the work-budget seam takes the same promoted-
        // validation posture as $n (S47 idiom, static refusal). A zero
        // budget would silence every extension while all input-size guards
        // stayed green — fail at the door, not in the field.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid TextRunHarvester maxExtensionComparisons (expected int<1, max>)');
        new TextRunHarvester(5, 0);
    }

    public function testSpreadCapsPremiseCensus(): void
    {
        // Vacuity guards for the S52 pins: the spread band must exist
        // (file cap strictly below the boilerplate ceiling), one knob must
        // carry both dimensions at 40, and the pair-demand arithmetic the
        // pins quote — 780 subsampled vs 2,016 exhaustive pairs per key,
        // the crowd sizes on either side of MAX_PAIRS — re-derives from
        // the live constants here. A MAX_DF/MAX_PAIRS edit moves this pin
        // first, exactly like testDictionaryCrowdMatchesMaxDfCeiling does
        // for its geometry.
        $this->assertLessThan(TextRunHarvester::MAX_DF, TextRunHarvester::MAX_SEED_FILES_PER_KEY, 'spread band below the boilerplate ceiling');
        $this->assertSame(TextRunHarvester::MAX_SEEDS_PER_PAIR, TextRunHarvester::MAX_SEED_FILES_PER_KEY, 'one spread value, both dimensions');
        $sub = intdiv(TextRunHarvester::MAX_SEED_FILES_PER_KEY * (TextRunHarvester::MAX_SEED_FILES_PER_KEY - 1), 2);
        $old = intdiv(TextRunHarvester::MAX_DF * (TextRunHarvester::MAX_DF - 1), 2);
        $this->assertSame(780, $sub, 'C(40,2): the post-fix per-key pair demand');
        $this->assertSame(2016, $old, 'C(64,2): the monopolising per-key demand');
        $this->assertLessThan(TextRunHarvester::MAX_PAIRS, 100 * $sub, 'the 100-family crowd no longer evicts (pin 2 premise)');
        $this->assertGreaterThan(TextRunHarvester::MAX_PAIRS, 258 * $sub, 'but a 258-family crowd still can (eviction pin premise)');
    }

    /**
     * roster-S52 seam: the rank set behind pass B's spread selection —
     * private static, reflection-driven in the sampleSeeds() idiom above.
     *
     * @return array<int, true>
     */
    private function rankSet(int $total, int $cap): array
    {
        $seam = new \ReflectionMethod(TextRunHarvester::class, 'spreadRankSet');
        return $seam->invoke(new TextRunHarvester(), $total, $cap);
    }

    public function testSpreadRankSetIsExhaustiveBelowCapAndMatchesTheSampleMapAboveIt(): void
    {
        // The equality lemma at the rank seam: below the cap every rank is
        // admitted (exhaustive == spread — pass B reconstitutes the FULL
        // shared-key list, so corpora under MAX_SEEDS_PER_PAIR seed exactly
        // as the old materialised walk did); above it the admitted ranks
        // are precisely sample()'s positions, cross-checked against the
        // materialiser on addressable keys for the S49 boundary cells.
        $cap = TextRunHarvester::MAX_SEEDS_PER_PAIR;
        foreach ([1, 2, 39, 40] as $total) {
            $this->assertSame(range(0, $total - 1), array_keys($this->rankSet($total, $cap)), "c={$total}: exhaustive below the cap");
        }
        foreach ([41, 78, 79, 80, 120, 240, 1000] as $total) {
            $got  = array_keys($this->rankSet($total, $cap));
            $this->assertCount($cap, $got, "c={$total}: exactly cap ranks above the cap");
            $keys   = $this->keyedRange($total);
            $picked = $this->sampleSeeds($keys, $cap);
            $this->assertSame(
                array_map(static fn (int $r): string => $keys[$r], $got),
                $picked,
                "c={$total}: stream-rank selection and materialised sampling agree",
            );
        }
    }

    /**
     * roster-S52 recall fixture: a TEMPLATE group — $count files whose
     * blanked streams are one identical template of $len position-unique
     * punct tokens ('q' + offset: every window digest lives at exactly one
     * offset per file, so each pair shares len-n keys, every anchor sits
     * at shift 0, and each key's df is the group size).
     *
     * @return list<TextFileTokens>
     */
    private function templateGroup(int $count, int $len, string $tag): array
    {
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $tokens = $this->positionedTokens(array_map(static fn (int $p): string => 'q' . $p, range(0, $len - 1)));
        $files  = [];
        for ($f = 0; $f < $count; $f++) {
            $files[] = new TextFileTokens(sprintf('/tmp/%s%02d.js', $tag, $f), $profile, $tokens);
        }
        return $files;
    }

    /**
     * roster-S52 fixture: $buckets exact-window stub buckets (the
     * stubBuckets() stream construction, one distinct punct key per
     * bucket at df=64) without the twin pair, for the caps-interplay pin.
     *
     * @return list<TextFileTokens>
     */
    private function bucketCrowd(int $buckets): array
    {
        $alpha = ['!', '#', '%', '&', '(', ')', '+', ',', '.', ':', ';', '=', '?', '@',
                  '[', ']', '{', '}', '~', '^', '|', '<', '>', '-'];
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $files = [];
        for ($b = 0; $b < $buckets; $b++) {
            $tokens = array_map(
                static fn (string $tok): TextToken => new TextToken(TextToken::KIND_PUNCT, $tok, 1, 0, 1, $tok),
                [$alpha[intdiv($b, 24)], $alpha[$b % 24], '.', '-', '='],
            );
            for ($f = 0; $f < 64; $f++) {
                $files[] = new TextFileTokens(sprintf('/tmp/c%03d_%02d.js', $b, $f), $profile, $tokens);
            }
        }
        return $files;
    }

    public function testEightMemberTemplateGroupPairsExhaustively(): void
    {
        // Acceptance-3 recall spot, small side of the boundary: a group
        // under BOTH spread caps (df=8 ≤ 40; 40 shared keys ≤ 40) pairs
        // exactly as the pre-S52 exhaustive walk did — every member
        // present, the full 0:44 agreement on every file, and a silent
        // notes(): below the caps no channel may fire, and a spread note
        // here would be the sampler claiming work it never did.
        $harvester = new TextRunHarvester();
        $map       = $this->runMap($harvester->harvest($this->templateGroup(8, 44, 't8')));
        $this->assertCount(8, $map);
        foreach ($map as $name => $list) {
            $this->assertSame(['0:44'], $list, $name);
        }
        $this->assertSame([], $harvester->notes());
    }

    public function testSixtyFourMemberGroupFormsSpreadPairsCoveringCrossRunAnchors(): void
    {
        // Acceptance-3 recall spot, big side of the interplay: the group
        // crosses the df spread cap, so its clique is the sampled 40 ranks
        // — the finding's point stands as the pin's shape: THE GROUP FORMS
        // PAIRS, not zero pairs, and the 40 evenly-spaced seeds of its 116
        // shared keys (gaps ≤ 3 windows on 116) extend the WHOLE 120-token
        // agreement on every sampled file — spread seeding costs the
        // crowd's tail files, never the run itself. Both note channels
        // fire at once in the fixed harvest-end order: 116 keys file-
        // subsampled (df=64 each), 780 pairs seed-subsampled (116 > 40).
        // The subsample rides the RANK-ordered file list, so reversing
        // the input list (roster-S50's probe direction) re-derives the
        // identical clique and story.
        $harvester = new TextRunHarvester();
        $map       = $this->runMap($harvester->harvest($this->templateGroup(64, 120, 't6')));
        $this->assertCount(40, $map);
        foreach ($map as $name => $list) {
            $this->assertSame(['0:120'], $list, $name);
        }
        $this->assertSame([$this->dfSpreadNote(116), $this->seedSpreadNote(780)], $harvester->notes());

        $rev = array_reverse($this->templateGroup(64, 120, 't6'));
        $h2  = new TextRunHarvester();
        $this->assertSame($map, $this->runMap($h2->harvest($rev)), 'the rank-ordered subsample is swap-invariant (S50 law, S52 dimension)');
        $this->assertSame([$this->dfSpreadNote(116), $this->seedSpreadNote(780)], $h2->notes());
    }

    public function testAlignedTemplateSeedsWalkTheRunOncePerPair(): void
    {
        // Leg 2, the seen-anchor census the mutation demands: aligned twins
        // across a 44-token run — 40 exhaustive seeds, one anchor each, ALL
        // at shift 0 inside the same maximal agreement. With the seen set
        // the pair spends ONE walk (~41 comparisons) and 39 free skips; the
        // 1,000-comparison budget seam therefore never fires. Delete the
        // seen-anchor check and all 40 anchors walk (~1,640 comparisons):
        // the budget trips mid-sweep and its note reddens this pin — the
        // finding's re-extension work, made observable. Run output is
        // identical either way by construction (the merge always proved the
        // repeats redundant); what is pinned is that the fix stopped
        // PAYING for them.
        $h   = new TextRunHarvester(5, 1000);
        $map = $this->runMap($h->harvest($this->templateGroup(2, 44, 't2')));
        $this->assertSame(['t200.js' => ['0:44'], 't201.js' => ['0:44']], $map);
        $this->assertSame([], $h->notes(), '40 aligned seeds, one walk: the run is seen work after the first anchor');
    }

    public function testWorkBudgetTripsHonestNoteAndKeepsReachedRuns(): void
    {
        // The budget half of leg 2 — the shape the seen set CANNOT bound:
        // one 20,000-token punct mass, a single window key at thousands of
        // positions, every anchor on a DIFFERENT diagonal (distinct shifts,
        // genuinely different walks). This is why the finding insists a
        // WORK cap exists where no input-size guard binds. With the seam
        // the sweep spends ~20k comparisons per diagonal and stops after
        // ~26 of them: the pair halts, says so once, and keeps the
        // agreement already recorded — degrade-with-note, never silent,
        // never discarding reached runs. (Default 50 M never fires this
        // note on any shipped fixture: every other pin asserts note
        // silence beside its runs, which is the no-trip census.)
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $tokens = $this->positionedTokens(array_fill(0, 20_000, '@'));
        $files  = [
            new TextFileTokens('/tmp/wa.js', $profile, $tokens),
            new TextFileTokens('/tmp/wb.js', $profile, $tokens),
        ];
        $h   = new TextRunHarvester(5, 500_000);
        $map = $this->runMap($h->harvest($files));
        $this->assertSame(['wa.js' => ['0:20000'], 'wb.js' => ['0:20000']], $map, 'the reached agreement survives the trip');
        $this->assertSame([$this->workNote(500_000, 1)], $h->notes());
    }

    public function testWorkBudgetTripsOncePerPairAcrossSeedKeys(): void
    {
        // fix1 (r1 M1): the trip census counts tripped PAIRS, not trip
        // EVENTS. The pin the single-key fixture above cannot be: ONE pair
        // over a REPEATED-KEY stream — ('@'×400 + '#'×400) × 3, whose
        // ten distinct window keys (the binary alphabet makes 5-gram
        // CONTENT the unit: pure masses plus boundary shapes; measured, not
        // hand-derived) ALL carry multiple positions. That is load-bearing:
        // a single-occurrence key's sweep skips every seen anchor, COMPLETES
        // without tripping, and its end-of-body $tripped break would end the
        // seeds loop even under the broken continue-3 — an earlier
        // 3-mass-and-mix-boundary version of this fixture died exactly that
        // way (green on the mutant, i.e. vacuous). Here every seed sweep
        // meets an unseen diagonal BEFORE completing: the first walk
        // (identical streams agree all 2,400 tokens) charges ~2,397 against
        // the 1,000 seam, and under continue 3 each of the later nine keys
        // re-trips at its first unseen anchor — the clone run counted TEN
        // EVENTS for this one pair (red tail pasted in the impl fix1
        // section); under break 2 the first trip lands on the $tripped
        // guard and ends the seeds loop — ONE pair named, and the reached
        // 0:2400 agreement stands (identical runs both ways: the trips
        // already stopped the work; only the disclosed number moves).
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $tokens = $this->positionedTokens(array_merge(
            array_fill(0, 400, '@'),
            array_fill(0, 400, '#'),
            array_fill(0, 400, '@'),
            array_fill(0, 400, '#'),
            array_fill(0, 400, '@'),
            array_fill(0, 400, '#'),
        ));
        $files = [
            new TextFileTokens('/tmp/ma.js', $profile, $tokens),
            new TextFileTokens('/tmp/mb.js', $profile, $tokens),
        ];
        $h   = new TextRunHarvester(5, 1000);
        $map = $this->runMap($h->harvest($files));
        $this->assertSame(['ma.js' => ['0:2400'], 'mb.js' => ['0:2400']], $map, 'the reached agreement survives the trip');
        $this->assertSame(
            [$this->workNote(1000, 1)],
            $h->notes(),
            'ten repeated-key sweeps, one tripped pair: events must not masquerade as pairs',
        );
    }

    public function testPairCapStillEvictsBeyondTheSpreadCaps(): void
    {
        // MAX_PAIRS's firing surface stays observable after the spread cap
        // shrank each key's pair demand from C(64,2)=2,016 to C(40,2)=780:
        // 258 buckets still demand 258 × 780 = 201,240 — past 200,000 — so
        // the eviction note keeps its exact pre-fix text (byte-identical:
        // pair-cap semantics UNCHANGED by this step) and the df-spread
        // census pins the interplay — pass A had visited 257 keys (256
        // whole buckets, then the 200,001st new-pair attempt mid-bucket)
        // when the cap broke the stream, and pass B mirrored the break
        // without touching a count.
        $harvester = new TextRunHarvester();
        $harvester->harvest($this->bucketCrowd(258));
        $this->assertSame([self::CAP_NOTE, $this->dfSpreadNote(257)], $harvester->notes());
    }

    // ------------------------------------------------------------------
    // roster-S53 (fixes roster-069): the retired per-pair sort and the
    // order-encoded int pair ids.
    // ------------------------------------------------------------------

    /**
     * roster-S53 seam: pairId() is private static; reflection drives it
     * in the sampleSeeds()/rankSet() idiom.
     */
    private function mintId(int $a, int $b, int $f): int
    {
        $seam = new \ReflectionMethod(TextRunHarvester::class, 'pairId');
        return $seam->invoke(new TextRunHarvester(), $a, $b, $f);
    }

    /** @return array{0:int, 1:int} */
    private function splitId(int $id, int $f): array
    {
        $seam = new \ReflectionMethod(TextRunHarvester::class, 'splitPairId');
        return $seam->invoke(new TextRunHarvester(), $id, $f);
    }

    public function testPairIdRoundTripIsExactAndCollisionFree(): void
    {
        // Acceptance-2: every (a, b) over [0,F)×[0,F) decodes back to
        // itself and the whole grid lands on distinct ids — mixed-radix
        // injectivity by quotient/remainder mod F. Asserted exhaustively
        // at the small cells; F=300 is the census (90,000 ids, all
        // unique) plus corner round-trips so the pin stays light. The
        // harvester mints rank-low endpoint first — rank-positional, not
        // numeric — and the two orientations mint different ids by
        // design; only one is ever created per pair, and the emission
        // pin below covers that half. A wrong radix (fixed multiplier),
        // a swapped operand, or drift in splitPairId reddens here.
        foreach ([2, 8] as $f) {
            $seen = [];
            for ($a = 0; $a < $f; $a++) {
                for ($b = 0; $b < $f; $b++) {
                    $id = $this->mintId($a, $b, $f);
                    $this->assertSame([$a, $b], $this->splitId($id, $f), "F={$f}: ({$a},{$b}) round trip");
                    $seen[$id] = true;
                }
            }
            $this->assertCount($f * $f, $seen, "F={$f}: distinct pairs, distinct ids");
        }
        $seen = [];
        for ($a = 0; $a < 300; $a++) {
            for ($b = 0; $b < 300; $b++) {
                $seen[$this->mintId($a, $b, 300)] = true;
            }
        }
        $this->assertCount(90_000, $seen, 'F=300: no two pairs collide on the id');
        $this->assertSame([299, 0], $this->splitId($this->mintId(299, 0, 300), 300));
        $this->assertSame([0, 299], $this->splitId($this->mintId(0, 299, 300), 300));
        $this->assertNotSame($this->mintId(7, 3, 100), $this->mintId(3, 7, 100), 'orientation is honest');
    }

    public function testPairIdCeilingHoldsForEveryCorpusThatCanExist(): void
    {
        // Ceiling math behind pairId()'s docblock, pinned: the radix F
        // keeps every id a*F+b below F*F, which stays int territory up
        // to floor(sqrt(PHP_INT_MAX)) = 3,037,000,499 files; one past it
        // the multiplication overflows to float (the shape a real breach
        // would take). 3.04 billion live TextFileTokens cannot be a scan
        // list, so the encoding is unbounded in practice — this pin is
        // the arithmetic witness, not a runtime guard.
        $ceiling = (int) sqrt(PHP_INT_MAX);
        $this->assertSame(3_037_000_499, $ceiling, 'floor(sqrt(PHP_INT_MAX))');
        $this->assertIsInt($ceiling * $ceiling, 'at the ceiling, F*F stays an int');
        $this->assertIsFloat(($ceiling + 1) * ($ceiling + 1), 'one past it is float — the bound is real arithmetic');
    }

    public function testSpreadBandSeedStreamOrderPinsEmissionOrder(): void
    {
        // roster-S53 ORDER PIN. The t6 crowd (64 files of one 120-token
        // template: 116 shared keys per pair, above the seed spread cap)
        // drives BOTH order channels the retired per-pair sort certified:
        // WHICH 40 of the 116 stream-sorted keys seed every pair, and
        // the creation order the extension loop walks (pair ids ride a
        // FLAT int map — insertion order is creation order; a nested
        // [$a][$b] regrouping would reorder this exact list). The 40-row
        // emission order and both note lines are the values a
        // sort-intact harvest produced at tip c9c5680 — pasted from the
        // /tmp/r53 treeA differential (zero-golden: expectations from the
        // OLD behaviour). runMap() sorts rows and hides an order break;
        // this face cannot. Deleting ksort($byKey), moving the single
        // sort venue, or a mint that reorders creation reddens here, and
        // the reverse-input leg re-asserts the S50 content-stability law
        // at emission order (probe-measured swap-equality).
        $files  = $this->templateGroup(64, 120, 't6');
        $h      = new TextRunHarvester();
        $rows   = $this->runRows($h->harvest($files));
        $expect = [
            't600.js:0-120', 't601.js:0-120', 't603.js:0-120', 't604.js:0-120',
            't606.js:0-120', 't608.js:0-120', 't609.js:0-120', 't611.js:0-120',
            't612.js:0-120', 't614.js:0-120', 't616.js:0-120', 't617.js:0-120',
            't619.js:0-120', 't621.js:0-120', 't622.js:0-120', 't624.js:0-120',
            't625.js:0-120', 't627.js:0-120', 't629.js:0-120', 't630.js:0-120',
            't632.js:0-120', 't633.js:0-120', 't635.js:0-120', 't637.js:0-120',
            't638.js:0-120', 't640.js:0-120', 't642.js:0-120', 't643.js:0-120',
            't645.js:0-120', 't646.js:0-120', 't648.js:0-120', 't650.js:0-120',
            't651.js:0-120', 't653.js:0-120', 't654.js:0-120', 't656.js:0-120',
            't658.js:0-120', 't659.js:0-120', 't661.js:0-120', 't663.js:0-120',
        ];
        $this->assertSame($expect, $rows);
        $this->assertSame([$this->dfSpreadNote(116), $this->seedSpreadNote(780)], $h->notes());
        $h2   = new TextRunHarvester();
        $rev  = array_reverse($files);
        $rows2 = $this->runRows($h2->harvest($rev));
        $this->assertSame($rows, $rows2, 'emission order is content-stable, not input-stable');
        $this->assertSame($h->notes(), $h2->notes());
    }

    public function testHeavySweepSpreadPairKeepsRunsAndNotes(): void
    {
        // roster-S53 spread-seam pin, pasted from the treeA (sort-intact)
        // differential: two identical 690-token streams — a 220-token
        // position-unique template, ten '!'x5 blobs separated by unique
        // junk, then the template again. The pair shares 221 keys, above
        // the 40 cap, so the seed list is stream-ORDER sampled: a list
        // arriving unsorted (or a moved sort venue) shifts the admitted
        // ranks, and whether the '!!!!!' mass key rides the sample moves
        // the note census (and, through the seen-anchor walk, the run
        // story). As measured: the mass key sits OUTSIDE the sampled 40,
        // the whole agreement lands once per file, and the single
        // disclosure is the seed-spread note. Swap-invariance re-rides
        // the S50 law at this shape.
        $tpl  = array_map(static fn (int $p): string => 'q' . $p, range(0, 219));
        $junk = [];
        for ($b = 0; $b < 10; $b++) {
            $junk = array_merge($junk, array_fill(0, 5, '!'));
            for ($t = 0; $t < 20; $t++) { $junk[] = 'j' . $b . '_' . $t; }
        }
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $tokens = $this->positionedTokens(array_merge($tpl, $junk, $tpl));
        $files  = [
            new TextFileTokens('/tmp/hv_a.js', $profile, $tokens),
            new TextFileTokens('/tmp/hv_b.js', $profile, $tokens),
        ];
        $h    = new TextRunHarvester();
        $rows = $this->runRows($h->harvest($files));
        $this->assertSame(['hv_a.js:0-690', 'hv_b.js:0-690'], $rows);
        $this->assertSame([$this->seedSpreadNote(1)], $h->notes());
        $h2 = new TextRunHarvester();
        $this->assertSame($rows, $this->runRows($h2->harvest(array_reverse($files))), 'swap-invariant at the spread seam');
        $this->assertSame($h->notes(), $h2->notes());
    }

    public function testMinifiedValidationBundlePairWithQuoteClassesHarvests(): void
    {
        // roster-058 acceptance: the plausible real-world shape — two
        // vendor-bundle files whose regex classes carry BOTH quote
        // families in different order (`(['"][^'"]...)` vs `(["'][^"']...)`).
        // Pre-fix the first quote opened a string and each file's whole
        // tail corrupted at DIFFERENT positions, so the twins did not even
        // blank alike. Post-fix every literal is one S token and the pair
        // harvests its full agreement. The file is spelled in minified
        // multi-line form only because the run floors (MIN_RUN_LINES)
        // reject single-line corpora by design.
        $srcA = <<<'JS'
        function check1(s){return /^[a-z]+(['"][^'"]*['"])?[a-z]+$/.test(s)&&s.length>0}
        function check2(s){return /^[a-z0-9]+$/.test(s)||/^[-_.0-9]+$/.test(s)}
        function check3(s){return String(s).replace(/[A-Z]+/g,function(c){return c.toLowerCase()})}
        function check4(s){return s.split(/[\s,;]+/).filter(function(p){return p.length>0})}
        function check5(s){return /[0-9]/.test(s)?Number(s):0}
        JS;
        $srcB = <<<'JS'
        function valid1(t){return /^[a-z]+(["'][^"']*["'])?[a-z]+$/.test(t)&&t.length>0}
        function valid2(t){return /^[a-z0-9]+$/.test(t)||/^[-0-9_.]+$/.test(t)}
        function valid3(t){return String(t).replace(/[A-Z]+/g,function(d){return d.toLowerCase()})}
        function valid4(t){return t.split(/[;,.\s]+/).filter(function(q){return q.length>0})}
        function valid5(t){return /[0-9]/.test(t)?Number(t):0}
        JS;
        $a = $this->ft('vendor_a.js', $srcA);
        $b = $this->ft('vendor_b.js', $srcB);

        // The lex census that makes the equality non-vacuous: six literals
        // per side, ZERO string tokens — the class quotes never flip mode.
        $profile = LangProfiles::profileFor('vendor_a.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        foreach (['vendor_a.js' => $srcA, 'vendor_b.js' => $srcB] as $name => $src) {
            $regex = 0;
            $strings = 0;
            foreach (TextTokenizer::tokenize($src, $profile) as $t) {
                if ($t->kind === TextToken::KIND_REGEX) {
                    $regex++;
                }
                if ($t->kind === TextToken::KIND_STRING) {
                    $strings++;
                }
            }
            $this->assertSame(6, $regex, "{$name}: six regex literals, flags consumed with the body");
            $this->assertSame(0, $strings, "{$name}: no string token was minted from a class quote");
        }

        $this->assertSame($a->blanked(), $b->blanked(), 'quote-order/class-permutation inside literals is invisible to the stream');

        $runs = (new TextRunHarvester())->harvest([$a, $b]);
        $map  = $this->runMap($runs);
        $this->assertSame(
            ['vendor_a.js' => ['0:' . count($a->blanked())], 'vendor_b.js' => ['0:' . count($b->blanked())]],
            $map,
            'the pair is detected correctly with regex-aware lex',
        );
    }

    // ------------------------------------------------------------------
    // roster-S55 (fixes roster-068): the harvest() legs behind the
    // segments() seam — drain parity, per-leg pump ticks, and the cap
    // notes landing at the legs they describe (deterministic mid-run
    // ordering: done < total on the tick whose notes() first carries
    // them, no wall-clock anywhere).
    // ------------------------------------------------------------------

    /**
     * Drain gauge: advance segments() tick by tick, snapshotting notes()
     * at every yield boundary (the stage's watermark flush sees exactly
     * this list; its monotonicity is the notes() append-only law).
     *
     * @param list<TextFileTokens> $files
     * @return array{0: list<TextRun>, 1: list<array{tick: array{phase: string, done: int, total: int}, notes: list<string>}>}
     */
    private function drain(TextRunHarvester $h, array $files, int $every): array
    {
        $segments = $h->segments($files, $every);
        $frames   = [];
        foreach ($segments as $tick) {
            $frames[] = ['tick' => $tick, 'notes' => $h->notes()];
        }

        return [$segments->getReturn(), $frames];
    }

    /** @param list<array{tick: array{phase: string, done: int, total: int}, notes: list<string>}> $frames */
    private function firstNotedFrame(array $frames): ?array
    {
        foreach ($frames as $frame) {
            if ($frame['notes'] !== []) {
                return $frame;
            }
        }
        return null;
    }

    /** @return list<string> */
    private function phases(array $frames): array
    {
        return array_values(array_unique(array_map(
            static fn (array $frame): string => $frame['tick']['phase'],
            $frames,
        )));
    }

    public function testSegmentsRefusesEveryBelowOneAtTheDoor(): void
    {
        // The eager door is why segments() is a wrapper around the
        // generator method: a check INSIDE the body would wait for the
        // first advance and let a broken cadence reach the pump.
        $h = new TextRunHarvester();
        $h->segments([], 1); // boundary ticks only, proves $every=1 is admissible
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid TextRunHarvester every (expected int<1, max>)');
        $h->segments([], 0);
    }

    public function testConstructorRefusesMaxPairsBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid TextRunHarvester maxPairs (expected int<1, max>)');
        new TextRunHarvester(5, 1000, 0);
    }

    public function testSeamDrainIsParityWithHarvestAcrossCorporaAndKnobs(): void
    {
        // Acceptance-3 at the class door: harvest() is the drain wrapper,
        // so fresh-instance harvest, fresh-instance drain and fresh-
        // instance drain at three cadences (1, 7, the TICK_EVERY default
        // the stage passes) must return the SAME rows in the SAME order
        // with the SAME note story — the knob may only move tick
        // frequency, never a byte of the report.
        [$biteA, $biteB] = $this->budgetBiteFixtures();
        $crowd           = $this->dfCrowd(5);
        foreach ([[$biteA, $biteB], $crowd] as $case => $files) {
            $reference = new TextRunHarvester();
            $refRows   = $this->runRows($reference->harvest($files));
            $refNotes  = $reference->notes();
            foreach ([1, 7, TextRunHarvester::TICK_EVERY] as $every) {
                $drain = new TextRunHarvester();
                [$runs, $frames] = $this->drain($drain, $files, $every);
                $this->assertSame($refRows, $this->runRows($runs), "case {$case} every={$every}: drain rows identical");
                $this->assertSame($refNotes, $drain->notes(), "case {$case} every={$every}: drain notes identical");
                $this->assertNotSame([], $frames, "case {$case}: the seam yields ticks to pump");
            }
        }
    }

    public function testEmptyCorpusStillClosesAllFourBoundaryTicks(): void
    {
        // The legs' boundary ticks are unconditional: a tier that finds
        // nothing still tells the pump it walked (the old single call gave
        // the pump zero checkpoints on such a run).
        $h = new TextRunHarvester();
        [$runs, $frames] = $this->drain($h, [], 1);
        $this->assertSame([], $runs);
        $this->assertSame(['windows', 'formed', 'extended', 'merged'], array_column(array_column($frames, 'tick'), 'phase'));
        foreach ($frames as $frame) {
            $this->assertSame(0, $frame['tick']['total'], "{$frame['tick']['phase']}: zero-work total");
        }
        $this->assertSame([], $h->notes());
    }

    public function testEveryLegYieldsAtLeastOnePumpAtCadenceOne(): void
    {
        // Seam-count pin: with every=1 each leg that has work ticks at
        // least once, and every leg closes with its boundary — the pump
        // contract is per-phase, not merely per-run.
        [$a, $b] = $this->budgetBiteFixtures();
        $h       = new TextRunHarvester();
        [, $frames] = $this->drain($h, [$a, $b], 1);
        $phases = $this->phases($frames);
        foreach (['census', 'seeding', 'windows', 'forming-a', 'forming-b', 'formed', 'extending', 'extended', 'merging', 'merged'] as $phase) {
            $this->assertContains($phase, $phases, "leg {$phase} must pump at cadence 1");
        }
    }

    public function testWorkTripNoteRidesTheFirstTripMidLegWithExactCensus(): void
    {
        // Acceptance-2's spine. Three identical 2,400-token streams form
        // three pairs at seam (5, 1500); pair 0 walks once (~2,397
        // charged), trips at its second unseen anchor, and every LATER
        // pair is guaranteed one visit-1 trip with no position sweep ever
        // advancing again (proof in harvestSegments). So at the first
        // trip the workTrippedPairs census is already final — the note
        // names all THREE pairs while pairs 1 and 2 have not even been
        // reached: the tick that first carries it reads done=1 < total=3,
        // and the completed drain's notes/harvest stay byte-identical to
        // the old tail-push form.
        $profile = LangProfiles::profileFor('x.js');
        $this->assertNotNull($profile, 'fixture premise: .js has a profile');
        $tokens = $this->positionedTokens(array_merge(
            array_fill(0, 400, '@'),
            array_fill(0, 400, '#'),
            array_fill(0, 400, '@'),
            array_fill(0, 400, '#'),
            array_fill(0, 400, '@'),
            array_fill(0, 400, '#'),
        ));
        $files = [
            new TextFileTokens('/tmp/ma.js', $profile, $tokens),
            new TextFileTokens('/tmp/mb.js', $profile, $tokens),
            new TextFileTokens('/tmp/mc.js', $profile, $tokens),
        ];

        $drain = new TextRunHarvester(5, 1500);
        [$runs, $frames] = $this->drain($drain, $files, 1);

        $first = $this->firstNotedFrame($frames);
        $this->assertNotNull($first, 'the trip note must surface');
        $this->assertSame('extending', $first['tick']['phase'], 'the budget note rides the extension leg itself');
        $this->assertSame(1, $first['tick']['done']);
        $this->assertSame(3, $first['tick']['total']);
        $this->assertGreaterThan($first['tick']['done'], $first['tick']['total'], 'note lands while pairs remain unwalked');
        $this->assertSame([$this->workNote(1500, 3)], $first['notes'], 'the predicted census IS the final census');
        $this->assertSame([$this->workNote(1500, 3)], $drain->notes(), 'and nothing else ever pushed');

        $reference = new TextRunHarvester(5, 1500);
        $refRows   = $this->runRows($reference->harvest($files));
        $this->assertSame($refRows, $this->runRows($runs), 'drain rows == harvest rows');
        $this->assertSame($reference->notes(), $drain->notes(), 'drain notes == harvest notes');
        $this->assertContains('ma.js:0-2400', $refRows, 'the reached agreement survives the trip');
        $this->assertContains('mb.js:0-2400', $refRows);
    }

    public function testSpreadNotesLandAtTheFormedSeamBeforeAnyExtensionTick(): void
    {
        // Acceptance-2 at the spread channels: a 41-file crowd puts every
        // one of its 5 keys above MAX_SEED_FILES_PER_KEY, so the df-spread
        // note is due the moment pair formation closes — and the seam
        // pushes it at 'formed', where the old tail left it queued behind
        // the whole extension leg. done<total is not available on the
        // forming ramps here (5 keys total), but phase ORDER is the
        // deterministic observable: the first frame carrying the note is
        // the 'formed' boundary itself, and the 'extending' frames that
        // follow still see it (mid-leg visibility).
        $files = $this->dfCrowd(41);
        $h     = new TextRunHarvester();
        [$runs, $frames] = $this->drain($h, $files, 1);

        $first = $this->firstNotedFrame($frames);
        $this->assertNotNull($first);
        $this->assertSame('formed', $first['tick']['phase'], 'the spread note must ride the leg it describes');
        $this->assertSame([$this->dfSpreadNote(5)], $first['notes']);
        $ext = array_values(array_filter($frames, static fn (array $f): bool => $f['tick']['phase'] === 'extending'));
        $this->assertNotSame([], $ext, 'fixture premise: the extension leg does tick');
        $this->assertSame([$this->dfSpreadNote(5)], $ext[0]['notes'], 'note visible while extension runs');
        $this->assertSame([$this->dfSpreadNote(5)], $h->notes());
        $this->assertNotSame([], $runs);
    }

    public function testPairCapNoteFiresInlineMidFormationAtTheSeam(): void
    {
        // The MAX_PAIRS leg at a seam cap (the roster-S55 maxPairs knob —
        // test-only, CLI untouched): 258 buckets × 780 sampled pairs each
        // would demand 201,240; the cap of 100 stops pass A inside its
        // FIRST key, so the eviction note must surface on the next tick —
        // during forming-b at done=1 of 258 — while 257 keys and every
        // extension leg are still ahead. The old code pushed it at the
        // same site but with no pump in between: invisible until the
        // stall. The [cap, df-spread(1)] order and the harvest-parity
        // pins ride it.
        $files = $this->bucketCrowd(258);
        $h     = new TextRunHarvester(5, TextRunHarvester::MAX_EXTENSION_COMPARISONS, 100);
        [$runs, $frames] = $this->drain($h, $files, 1);

        $capNote = sprintf(
            'token tier: candidate-pair cap %d reached; remaining files kept their seed keys but formed no new pairs this run',
            100,
        );
        $first = $this->firstNotedFrame($frames);
        $this->assertNotNull($first);
        $this->assertSame('forming-b', $first['tick']['phase'], 'the cap note surfaces while the mirrored stream replays');
        $this->assertSame(1, $first['tick']['done']);
        $this->assertSame(258, $first['tick']['total']);
        $this->assertSame([$capNote], $first['notes']);

        $dfFrame = null;
        foreach ($frames as $frame) {
            if (count($frame['notes']) === 2) {
                $dfFrame = $frame;
                break;
            }
        }
        $this->assertNotNull($dfFrame, 'the df-spread census note lands later on the same list');
        $this->assertSame('formed', $dfFrame['tick']['phase'], 'formation closed (cap-broken) — the spread census is due at its boundary');
        $this->assertSame($capNote, $dfFrame['notes'][0]);
        $this->assertSame($this->dfSpreadNote(1), $dfFrame['notes'][1], 'only the visited key counted spread');

        $reference = new TextRunHarvester(5, TextRunHarvester::MAX_EXTENSION_COMPARISONS, 100);
        $this->assertSame($this->runRows($reference->harvest($files)), $this->runRows($runs));
        $this->assertSame($reference->notes(), $h->notes());
    }

    public function testDrainRepeatsIdenticallyAcrossFreshInstances(): void
    {
        // Acceptance-3 repeat leg: two fresh full drains at a non-
        // boundary cadence produce the identical rows, order and note
        // story (the harvest() twin pin's seam counterpart).
        [$a, $b] = $this->budgetBiteFixtures();
        $first   = new TextRunHarvester();
        [$runs1, $frames1] = $this->drain($first, [$a, $b], 3);
        $second  = new TextRunHarvester();
        [$runs2, $frames2] = $this->drain($second, [$a, $b], 3);
        $this->assertSame($this->runRows($runs1), $this->runRows($runs2));
        $this->assertSame($first->notes(), $second->notes());
        $this->assertSame(array_column(array_column($frames1, 'tick'), 'phase'), array_column(array_column($frames2, 'tick'), 'phase'), 'the tick script itself is a deterministic function of the corpus and the knob');
    }

    /**
     * roster-S56 (fixes roster-062): the max_df ratio → effective-count map.
     * n_eff = max(2, min(MAX_DF, ceil(ratio × corpusFiles))) — ceil rounds
     * the file-share UP (AST-tier parity, NgramInvertedIndex::maxDfFor), the
     * min saturates at the ceiling (ratio = 1 is a no-op of the pre-knob
     * screen), the max floors at 2 (ratio → 0 collapses onto the screen's
     * own ≥ 2 leg; roster-S48's below-window gate stays composed).
     */
    public function testEffectiveDfCapFormulaAndBoundaries(): void
    {
        $cases = [
            [100, 0.50, 50, 'the contract example: half a 100-file corpus'],
            [100, 1.00, 64, 'ratio 1 saturates at MAX_DF — byte-identical no-op'],
            [100, 0.00, 2, 'ratio 0 collapses onto the screen floor'],
            [1000, 0.90, 64, 'large corpora stay under the constant ceiling'],
            [3, 0.50, 2, 'ceil(1.5) = 2 — the floor and the ceiling meet'],
            [7, 0.50, 4, 'ceil(3.5) = 4 — UP, not toward zero'],
            [2, 0.01, 2, 'ceil(0.02) = 1 floored to 2, never 0 or 1'],
            [65, 0.50, 33, 'odd corpus: ceil(32.5) = 33'],
        ];
        foreach ($cases as [$files, $ratio, $want, $why]) {
            $this->assertSame($want, TextRunHarvester::effectiveDfCap($files, $ratio), $why);
        }
    }

    public function testBoundDfCapScreensTheHighDfFamilyTheConstantLetsThrough(): void
    {
        // The roster-062 proof: the SAME 41-file family clears the constant
        // (df 41 ≤ 64 → matched) and is screened by a knob-bound cap
        // (ceil(41 × 0.5) = 21 < 41 → never seeds). Old-vs-new verdict sets
        // of one corpus — the knob is no longer silently ignored here.
        $family = implode("\n", array_fill(0, 4, 'if ( state == null ) { return defaults ; }'));
        $files  = [];
        for ($i = 0; $i < 41; $i++) {
            $files[] = $this->ft('s' . $i . '.js', $family . "\nuniq" . $i . ' = ' . $i . ';');
        }

        $default = (new TextRunHarvester())->harvest($files);
        $this->assertCount(40, $default, 'constant posture (default): the 41-file family seeds — 40 members pair (one sits outside the roster-S52 spread subsample), the 41st lands unscreened');

        $bound = (new TextRunHarvester(maxSharedFiles: TextRunHarvester::effectiveDfCap(41, 0.5)))->harvest($files);
        $this->assertSame([], $bound, 'knob-bound cap 21: df 41 is boilerplate — skipped, not matched, no spread note to write');
    }

    public function testSaturatedCapEqualsConstantPostureByteExactly(): void
    {
        // ratio = 1 end of the formula: the bound cap reads exactly like
        // the untouched constant — a no-op, the mapping's safe high end.
        $family = implode("\n", array_fill(0, 4, 'if ( state == null ) { return defaults ; }'));
        $files  = [];
        for ($i = 0; $i < 41; $i++) {
            $files[] = $this->ft('s' . $i . '.js', $family . "\nuniq" . $i . ' = ' . $i . ';');
        }

        $default  = $this->runMap((new TextRunHarvester())->harvest($files));
        $saturated = $this->runMap((new TextRunHarvester(maxSharedFiles: TextRunHarvester::MAX_DF))->harvest($files));
        $this->assertSame($default, $saturated, 'cap == MAX_DF is the constant verbatim — same verdict set');
        $this->assertNotSame([], $default, 'premise: the family matched on both sides');
    }

    public function testDfCapSeamRefusesBelowTheScreensFloor(): void
    {
        // S47-door parity: the seam family guards its entry; 0 and 1 are
        // not states the mapping can express (the screen's own ≥ 2 leg is
        // its floor), and null stays the 'unbound' default.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid TextRunHarvester maxSharedFiles (expected int<2, max> or null)');
        new TextRunHarvester(maxSharedFiles: 1);
    }
}
