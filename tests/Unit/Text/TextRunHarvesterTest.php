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
        // roster-S51 (fixes roster-066): the construction-site guard
        // `if (!isset($pos[$fi][$key])) $df[$key] = ... + 1` replaces the
        // retired $seen table's per-(file, key) census. A 64-file crowd sits
        // EXACTLY on the MAX_DF ceiling: counted per file every key survives
        // (df = 64 ≤ MAX_DF) and the full 0:40 agreement harvests on all 64
        // files. Remove the !isset arm and df inflates to ~448 per key
        // (64 files × 7 incidences) — the whole crowd screens as boilerplate
        // and this assert reddens to []. The pair-cap budget never moves
        // (2016 pairs of 5 keys, far under MAX_PAIRS), so notes() staying
        // silent is part of the census, not an afterthought.
        $harvester = new TextRunHarvester();
        $runs      = $harvester->harvest($this->dfCrowd(self::MAX_DF_FILES));
        $map       = $this->runMap($runs);
        $this->assertCount(self::MAX_DF_FILES, $map, 'df == MAX_DF is inside the ceiling: every file pairs');
        foreach ($map as $name => $list) {
            $this->assertSame(['0:40'], $list, "{$name}: the whole agreement is harvested");
        }
        $this->assertSame([], $harvester->notes());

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
}
