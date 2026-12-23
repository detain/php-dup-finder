<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\CallProtocolRow;
use Phpdup\Census\CallSequenceCensus;

/**
 * Item 3.5 census (MINE-E): sliding-window support over the one 'calls'
 * row stream. Windows are contiguous, 2..4 long; support counts every
 * site (any list holding the window, cross-file through the two-pass
 * locations); maximalRows applies the substrate's NestedFamilySuppression
 * on immediate-extension edges; arg tables ride the corpus-complete
 * per-call witness bags (slot = call position in the window).
 */
final class CallSequenceCensusTest extends TestCase
{
    /** @param list<string> $names @param list<int> $lines @param list<list<string>> $args */
    private static function record(array $names, array $lines, array $args, int $first = 1, int $last = 99): string
    {
        return json_encode([[
            'names'     => $names,
            'lines'     => $lines,
            'args'      => $args,
            'firstLine' => $first,
            'lastLine'  => $last,
        ]], JSON_THROW_ON_ERROR);
    }

    public function testWindowEnumerationCounts(): void
    {
        $census = new CallSequenceCensus();
        $census->recordFileJson('a.php', self::record(['a', 'b', 'c'], [2, 3, 4], [[], [], []]));
        self::assertSame(3, $census->windowCount(), 'ab, bc and abc — contiguous only');
        self::assertSame(3, $census->sitesTotal());
        self::assertSame(1, $census->sitesOf("a\0b"));
        self::assertSame(1, $census->sitesOf("b\0c"));
        self::assertSame(0, $census->sitesOf("a\0c"), 'non-contiguous pairs are never windows');
        self::assertSame([], $census->rows(), 'single-site windows are support-invisible');
    }

    public function testCrossFileSupportRowsAndLocations(): void
    {
        $census = new CallSequenceCensus();
        $census->recordFileJson('alpha.php', self::record(['init', 'exec'], [7, 9], [['u1'], []]));
        $census->recordFileJson('beta.php', self::record(['init', 'exec'], [4, 6], [['u2'], []]));

        $rows = $census->rows();
        self::assertCount(1, $rows);
        self::assertSame(['init', 'exec'], $rows[0]->names);
        self::assertSame(2, $rows[0]->sites);
        self::assertSame(2, $rows[0]->files);
        self::assertSame(2, $rows[0]->length);
        self::assertSame(['alpha.php:7', 'beta.php:4'], $rows[0]->locations,
            'canonical lowest file:line samples, one per sighting');
    }

    public function testMaximalSuppressionOnExtensionEdges(): void
    {
        $census = new CallSequenceCensus();
        foreach (['f1.php', 'f2.php', 'f3.php'] as $f) {
            $census->recordFileJson($f, self::record(['a', 'b', 'c'], [1, 2, 3], [[], [], []]));
        }
        // ab, bc and abc all reach support 3; abc extends both smaller
        // windows at every site, so the maximal ledger is the 3-chain.
        $maximal = $census->maximalRows();
        self::assertCount(1, $maximal);
        self::assertSame(['a', 'b', 'c'], $maximal[0]->names);
        self::assertCount(3, $census->rows(), 'support-filtered rows keep all three');
    }

    public function testDifferingConstantTableIsCorpusComplete(): void
    {
        $census = new CallSequenceCensus();
        foreach (['f1.php', 'f2.php'] as $f) {
            $census->recordFileJson($f, self::record(['init', 'setopt'], [1, 2], [
                ['https://api.example.com/x'],
                ['CURLOPT_RETURNTRANSFER=>true', 'CURLOPT_SSL_VERIFYPEER=>false'],
            ]));
        }
        $census->recordFileJson('f3.php', self::record(['init', 'setopt'], [1, 2], [
            ['https://api.example.com/y'],
            ['CURLOPT_RETURNTRANSFER=>true', 'CURLOPT_SSL_VERIFYPEER=>true'],
        ]));

        $rows  = $census->rows();
        self::assertCount(1, $rows);
        $table = $rows[0]->argDiff;
        self::assertCount(2, $table, 'both slots differ: the URLs 2:1 and the option bag with a 2/1 split');

        [$slot0, $slot1] = $table;
        self::assertSame(0, $slot0['slot']);
        self::assertSame(['https://api.example.com/x', 'https://api.example.com/y'], array_column($slot0['values'], 'token'));
        self::assertSame([2, 1], array_column($slot0['values'], 'sites'));

        self::assertSame(1, $slot1['slot']);
        self::assertSame('setopt', $slot1['call']);
        self::assertSame(0, $slot1['none']);
        self::assertSame(
            ['CURLOPT_RETURNTRANSFER=>true', 'CURLOPT_SSL_VERIFYPEER=>false', 'CURLOPT_SSL_VERIFYPEER=>true'],
            array_column($slot1['values'], 'token'),
            'count desc, then token asc — the universal RETURNTRANSFERTRUE rides with the split (bag truth)',
        );
        self::assertSame([3, 2, 1], array_column($slot1['values'], 'sites'),
            'corpus-complete counters, not sample-windowed: 2 false, 1 true in full');
    }

    public function testEmptyStringWitnessSpellingFlowsThroughTables(): void
    {
        // r1 CRITICAL-1 cure (miner side): the empty-string argument
        // spells as "''" (its own source spelling), so the shape that
        // used to abort armed runs — preg_replace's '' replacement,
        // implode('') glue — rides the tables like any other witness.
        $census = new CallSequenceCensus();
        $census->recordFileJson('e1.php', self::record(['preg_replace', 'finish'], [2, 3], [["''"], ['/x/']]));
        $census->recordFileJson('e2.php', self::record(['preg_replace', 'finish'], [2, 3], [["''"], ['/x/']]));
        $census->recordFileJson('e3.php', self::record(['preg_replace', 'finish'], [2, 3], [['/y/'], ['/x/']]));

        $rows = $census->rows();
        self::assertCount(1, $rows);
        self::assertSame(3, $rows[0]->sites);
        $table = $rows[0]->argDiff;
        self::assertCount(1, $table, 'only slot 0 differs — slot 1 is the universal /x/');
        self::assertSame(["''", '/y/'], array_column($table[0]['values'], 'token'),
            'the empty-string witness is a first-class token (count desc, token asc)');
        self::assertSame([2, 1], array_column($table[0]['values'], 'sites'));
        self::assertSame(0, $table[0]['none']);
    }

    public function testRawEmptyArgTokenStillRefused(): void
    {
        // The census guard stays meaningful as a wire-format contract:
        // a producer that emits a raw '' token is broken by definition;
        // the cure lives in the miner's vocabulary, not in loosening it.
        $census = new CallSequenceCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('calls record arg tokens must be non-empty strings');
        $census->recordFileJson('bad.php', self::record(['a', 'b'], [1, 2], [[''], []]));
    }

    public function testValuesPerSlotCap(): void
    {
        $tokens = [];
        for ($i = 0; $i < 11; $i++) {
            $tokens[] = "OPT_$i=>v";
        }
        $census = new CallSequenceCensus();
        foreach (['f1.php', 'f2.php'] as $f) {
            $census->recordFileJson($f, self::record(['wide', 'tail'], [1, 2], [$tokens, []]));
        }
        $rows = $census->rows();
        self::assertCount(1, $rows);
        $values = $rows[0]->argDiff[0]['values'];
        self::assertCount(CallProtocolRow::ARG_VALUES_PER_SLOT, $values, 'top-8 per slot (disclosed)');
        self::assertSame('OPT_0=>v', $values[0]['token'], 'all counts tie at 2: token-asc decides');
    }

    public function testPureHoleAndUniversalSlotsNeverTabled(): void
    {
        $census = new CallSequenceCensus();
        foreach (['f1.php', 'f2.php'] as $f) {
            $census->recordFileJson($f, self::record(['open', 'write'], [1, 2], [[], ['MODE_RW']]));
        }
        $rows = $census->rows();
        self::assertSame([], $rows[0]->argDiff,
            'a pure-hole slot is uniform-by-absence and a single universal token is no difference');
    }

    public function testSitesForMethodReceiverBlind(): void
    {
        $census  = new CallSequenceCensus();
        $census->recordFileJson('a.php', self::record(['getenv'], [5], [[]]));
        $census->recordFileJson('b.php', self::record(['Checkout::status'], [2], [[]]));

        self::assertSame(['callers' => 1, 'locations' => ['a.php:5']], $census->sitesForMethod('getenv'));
        $status = $census->sitesForMethod('status');
        self::assertSame(1, $status['callers'], 'the class part is not consulted (receiver-blind, disclosed)');
        self::assertSame(['b.php:2'], $status['locations']);
        self::assertSame(1, $census->sitesForMethod('STATUS')['callers'], 'method names match case-insensitively');
    }

    public function testSitesForMethodShortLegRidesTheVenue(): void
    {
        // roster-S02 single-venue proof inside the census: the
        // backslash-short leg now calls CensusNames::shortName, so a
        // one-letter-namespace spelling '\A\env' and a deeper 'A\B\env'
        // both join 'env' (byte-identical to the historic false-safe
        // spelling), while an unrelated name is never guessed.
        $census = new CallSequenceCensus();
        $census->recordFileJson('f.php', self::record(['\A\env', 'A\B\env', 'unwrap'], [2, 3, 4], [[], [], []], 2, 4));
        self::assertSame(
            ['callers' => 2, 'locations' => ['f.php:2', 'f.php:3']],
            $census->sitesForMethod('env'),
        );
    }

    public function testSitesForMethodExcludesHelperOwnBody(): void
    {
        $census = new CallSequenceCensus();
        $census->recordFileJson('Env.php', self::record(['getenv', 'getenv', 'getenv'], [12, 17, 18], [[], [], []]));
        $census->recordFileJson('in.php', self::record(['getenv'], [3], [[]]));

        self::assertSame(4, $census->sitesForMethod('getenv')['callers'], 'unguarded: every sighting');
        $guarded = $census->sitesForMethod('getenv', 'Env.php', 10, 13);
        self::assertSame(3, $guarded['callers'], 'the definition span is not the helper calling itself');
        self::assertSame(['Env.php:17', 'Env.php:18', 'in.php:3'], $guarded['locations']);
    }

    public function testNameIndexOverflowCountsAsExternal(): void
    {
        $census = new CallSequenceCensus();
        $census->recordFileJson('busy.php', self::record(
            array_fill(0, 20, 'tick'),
            array_fill(0, 20, 4),
            array_fill(0, 20, []),
            4,
            4,
        ));
        $result = $census->sitesForMethod('tick', 'nowhere.php');
        self::assertSame(20, $result['callers'], 'capped stored lines still count as external occurrences');
        self::assertLessThanOrEqual(CallSequenceCensus::DEFAULT_SAMPLE_CAP, count($result['locations']));
    }

    public function testSampleCapEvictionKeepsLowestKey(): void
    {
        $census = new CallSequenceCensus(sampleCap: 2);
        foreach (['e1', 'e2', 'e3', 'e4'] as $stem) {
            $census->recordFileJson($stem . '.php', self::record(['dup', 'dup'], [1, 2], [[], []], 1, 2));
        }
        $rows = $census->rows();
        self::assertCount(1, $rows);
        self::assertSame(4, $rows[0]->sites, 'support is complete even where samples are capped');
        self::assertSame(['e1.php:1', 'e2.php:1'], $rows[0]->locations,
            'lowest file:line key survives eviction (SubtreeCensus law)');
    }

    public function testDeterminismUnderPermutedIngest(): void
    {
        $recs = [
            'f1.php' => self::record(['a', 'b', 'c', 'd'], [1, 2, 3, 4], [['x'], [], ['K=>v'], ['tail']]),
            'f2.php' => self::record(['a', 'b'], [7, 8], [['y'], ['K=>v']]),
            'f3.php' => self::record(['b', 'c', 'd'], [3, 4, 5], [[], ['K=>w'], ['tail']]),
        ];
        $build = static function (array $order) use ($recs): string {
            $census = new CallSequenceCensus();
            foreach ($order as $file) {
                $census->recordFileJson($file, $recs[$file]);
            }
            return json_encode(array_map(
                static fn(CallProtocolRow $r): array => [$r->names, $r->sites, $r->files, $r->locations, $r->argDiff],
                $census->maximalRows(),
            ), JSON_THROW_ON_ERROR);
        };
        self::assertSame($build(['f1.php', 'f2.php', 'f3.php']), $build(['f3.php', 'f1.php', 'f2.php']),
            'ingest order cannot move the ledger — sites are canonical-keyed');
    }

    public function testMalformedRecordsRefuseLoudly(): void
    {
        $census = new CallSequenceCensus();
        $this->expectException(\InvalidArgumentException::class);
        $census->recordFileJson('x.php', json_encode([['names' => ['a'], 'lines' => [1, 2], 'args' => [[]]]]));
    }

    // ---- roster-S01 belt (fixes roster-001/-013): names ride the
    // "\0"-joined window-key spine and tokens are the wire samples —
    // forge bytes / invalid UTF-8 refused with the guard block's idiom. ----

    public function testTokenBeltRefusesForgeBytes(): void
    {
        $census = new CallSequenceCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('calls record arg tokens must be UTF-8-clean and control-free');
        $census->recordFile('a.php', [[
            'names' => ['a', 'b'], 'lines' => [1, 2],
            'args'  => [["esc\x1Baped"], []], 'firstLine' => 1, 'lastLine' => 2,
        ]]);
    }

    public function testTokenBeltRefusesInvalidUtf8(): void
    {
        $census = new CallSequenceCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('calls record arg tokens must be UTF-8-clean and control-free');
        $census->recordFile('a.php', [[
            'names' => ['a', 'b'], 'lines' => [1, 2],
            'args'  => [["dangling\xC3"], []], 'firstLine' => 1, 'lastLine' => 2,
        ]]);
    }

    public function testNameBeltRefusesForgeBytes(): void
    {
        $census = new CallSequenceCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('calls record names must be UTF-8-clean and control-free');
        $census->recordFile('a.php', [[
            'names' => ["nu\x00lled", 'b'], 'lines' => [1, 2],
            'args'  => [[], []], 'firstLine' => 1, 'lastLine' => 2,
        ]]);
    }

    public function testBeltsKeepCleanMultibyteTokensAndNames(): void
    {
        // Non-vacuity: a clean é name and ellipsis token ride through —
        // the guard refuses garbage, never the fixed clip's own output.
        $census = new CallSequenceCensus();
        $census->recordFile('a.php', [[
            'names' => ['café', 'b'], 'lines' => [1, 2],
            'args'  => [["trunc\u{2026}"], []], 'firstLine' => 1, 'lastLine' => 2,
        ]]);
        $census->recordFile('b.php', [[
            'names' => ['café', 'b'], 'lines' => [5, 6],
            'args'  => [[], ["trunc\u{2026}"]], 'firstLine' => 5, 'lastLine' => 6,
        ]]);
        self::assertSame(2, $census->sitesOf("café\0b"), 'the multibyte name joins the key spine intact');
    }

    // ---- roster-S06 belt (fixes roster-034/-014): the NUL-join key law
    // is enforced, not asserted — no NUL in names (the spine byte), no
    // line below 1 (the ascending-sample eviction vector), and the
    // three fields must be POSITIONAL lists, never object decodes. ----

    public function testNulJoinReproPairCannotCollideWindowKey(): void
    {
        // The roster-034 repro: implode(['a', "b\0c"]) is byte-identical
        // to implode(['a', 'b', 'c']) — the two-name forged record joins
        // the real 3-chain's key, fabricating cross-file support for a
        // protocol that never occurred. Pre-guard this reddens: the craft
        // is admitted and sitesOf/filesOf jump to 2/2.
        $census = new CallSequenceCensus();
        $census->recordFileJson('clean.php', self::record(['a', 'b', 'c'], [1, 2, 3], [[], [], []]));
        try {
            $census->recordFileJson('forged.php', self::record(['a', "b\0c"], [4, 5], [[], []]));
            self::fail('a NUL-bearing name must be refused at admission');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('calls record names must be UTF-8-clean and control-free', $e->getMessage());
        }
        self::assertSame(1, $census->sitesOf("a\0b\0c"), 'the collision key stays the clean family\'s alone');
        self::assertSame(1, $census->filesOf("a\0b\0c"), 'the forged file never joined the protocol\'s site set');
    }

    public function testNegativeLineRefusedAndSampleEvictionSurvives(): void
    {
        // roster-014: lines sort into the capped ascending sample, whose
        // overflow evicts the HIGHEST key — a single 'lines=[-9,…]'
        // record permanently pushed real locations out of the surviving
        // window (locations were 'site.php:-9' + 'site.php:5', the 7
        // evicted). Post-guard the record is refused at admission and
        // the sample is untouched. Pre-guard this reddens on both the
        // refusal and the surviving-pair bytes.
        $census = new CallSequenceCensus(sampleCap: 2);
        foreach ([[5, 6], [7, 8], [9, 10]] as [$lo, $hi]) {
            $census->recordFileJson('site.php', self::record(['dup', 'dup'], [$lo, $hi], [[], []], $lo, $hi));
        }
        try {
            $census->recordFileJson('site.php', self::record(['dup', 'dup'], [-9, 8], [[], []], -9, 8));
            self::fail('a negative call line must be refused at admission');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('calls record lines must be >= 1', $e->getMessage());
        }
        self::assertSame(3, $census->sitesOf("dup\0dup"), 'support counted only the clean sightings');
        $rows = $census->rows();
        self::assertCount(1, $rows);
        self::assertSame(['site.php:5', 'site.php:7'], $rows[0]->locations,
            'the real locations survived: nothing was evicted by a line outside the file');
    }

    public function testZeroLineRefusedAtTheSameFloor(): void
    {
        // The law is '>= 1' — line 0 (and a pre-first-statement drift
        // forgery) rides the same ascending-sample vector below every
        // real location.
        $census = new CallSequenceCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('calls record lines must be >= 1');
        $census->recordFileJson('z.php', self::record(['dup', 'dup'], [0, 1], [[], []], 0, 1));
    }

    public function testObjectDecodedFieldsRefusedAtAdmission(): void
    {
        // A JSON-object decode passes is_array but is not positional:
        // with matching string keys the historic admission accepted it
        // and paired names/lines by KEY EQUALITY (insertion order is
        // payload-writable). array_is_list refuses. Pre-guard this
        // reddens: window "a\0b" would carry the object's support.
        $census = new CallSequenceCensus();
        $payload = json_encode([[
            'names' => (object) ['p' => 'a', 'q' => 'b'],
            'lines' => (object) ['p' => 1, 'q' => 2],
            'args'  => (object) ['p' => [], 'q' => []],
        ]], JSON_THROW_ON_ERROR);
        try {
            $census->recordFileJson('obj.php', $payload);
            self::fail('an object-decoded record must not pass positional-list admission');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('calls record names/lines/args must be positional lists', $e->getMessage());
        }
        self::assertSame(0, $census->windowCount(), 'nothing ingested from the refused record');
        self::assertSame(0, $census->tokenCount());
    }

    public function testObjectDecodedArgRowRefused(): void
    {
        // The per-call arg row's message already claimed "lists"; the
        // claim is now enforced — an object row used to flow through the
        // positional $tokens rebuild (key-loss by silent relabelling).
        $census = new CallSequenceCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('calls record args must be lists');
        $census->recordFile('r.php', [[
            'names' => ['a', 'b'], 'lines' => [1, 2],
            'args'  => [['k' => 'v'], []], 'firstLine' => 1, 'lastLine' => 2,
        ]]);
    }

    // ---- roster-S07 belt (fixes roster-019): the first-sighting names are
    // now recovered by exploding the "\0"-joined key, a reconstruction that
    // is exact ONLY under roster-S06's admission refusal of NUL-bearing
    // names (containsForgeBytes, src/Census/CallSequenceCensus.php:173).
    // This pin ingests a name set exercising every exotic arm at once —
    // backslash-qualified, multibyte, quote-and-slash-embedded, plain —
    // across two identical files so every window length (k=2..4) reaches
    // support. Rows must carry occurrence-order names (explode would put a
    // split name in the wrong slot), every row's names must re-implode to
    // the very key its counters live under (key-shape round-trip), and
    // maximalRows must still suppress the nested family (both edge legs
    // now read the minted $names column: $names[$i-1], $names[$i+k]). ----

    public function testWindowKeyRoundTripsExoticNames(): void
    {
        $chain = ['\A\env', 'café', "it's/a", 'z'];
        $census = new CallSequenceCensus();
        foreach (['p1.php', 'p2.php'] as $f) {
            $census->recordFileJson($f, self::record($chain, [1, 2, 3, 4], [[], [], [], []], 1, 4));
        }

        self::assertSame(6, $census->windowCount(), 'three pairs, two triples, one quad — contiguous only');

        $rows = $census->rows();
        self::assertCount(6, $rows);
        // All tie at 2 sites/2 files, so the names-asc leg decides: array
        // <=> compares count before elements, hence length bands (pairs,
        // triples, quad) each in ascending order.
        self::assertSame([
            ['\A\env', 'café'],
            ['café', "it's/a"],
            ["it's/a", 'z'],
            ['\A\env', 'café', "it's/a"],
            ['café', "it's/a", 'z'],
            ['\A\env', 'café', "it's/a", 'z'],
        ], array_map(static fn(CallProtocolRow $r): array => $r->names, $rows),
            'each row carries the window in occurrence order — explode would put a split name in the wrong slot');

        foreach ($rows as $row) {
            self::assertSame($row->sites, $census->sitesOf(implode("\0", $row->names)),
                'the stored names re-implode to the key their counters live under (explode round-trip)');
            self::assertSame($row->length, count($row->names), 'length matches the exploded slot count');
        }

        $full = $census->maximalRows();
        self::assertCount(1, $full);
        self::assertSame($chain, $full[0]->names, 'the 4-chain swallows its sub-windows via the extension edges');
        self::assertSame(['p1.php:1', 'p2.php:1'], $full[0]->locations,
            'window start line reads the same occurrence the key was minted from');
    }

    // ---- roster-S16 belt (fixes roster-003): both query doors are
    // indexed — the lazy lowercase-key bucket and the noteName-time
    // file→token reverse index — the sitesForMethod sample is bounded
    // AT ACCUMULATION through the one insertBounded venue, and every
    // lazy structure rides the S14 ingest-version discipline. ----

    public function testSitesForMethodSampleBoundedAtAccumulationNumericOrder(): void
    {
        // The survivors are the numerically-lowest sites under the one
        // canonical LocationOrder law: 'a.php:10' must NOT outrank
        // 'a.php:2' (the digit-boundary trap roster-S15 named), and the
        // bounded list equals the old full-collect + end-sort + slice
        // byte-for-byte. callers stays corpus-complete (4, not 3).
        $census = new CallSequenceCensus(sampleCap: 3);
        $census->recordFileJson('a.php', self::record(['util', 'util', 'util'], [10, 2, 9], [[], [], []]));
        $census->recordFileJson('b.php', self::record(['Util::util'], [1], [[]]));
        $answer = $census->sitesForMethod('util');
        self::assertSame(4, $answer['callers'], 'the count is never sampled, only the locations are');
        self::assertSame(['a.php:2', 'a.php:9', 'a.php:10'], $answer['locations'],
            'cap-lowest numeric survivors; the string-lex shape [10, 2, 9] never returns');
    }

    public function testSitesForMethodBucketFollowsIngestVersion(): void
    {
        // The stale-memo arm of the S14 discipline on the NEW lazy
        // index: the first query builds the bucket at version N, a late
        // recordFile bumps the version, and the next queries must see
        // both the grown witness for an old token and the brand-new
        // token that post-dates the first bucket build.
        $census = new CallSequenceCensus();
        $census->recordFileJson('a.php', self::record(['log'], [3], [[]]));
        self::assertSame(1, $census->sitesForMethod('log')['callers'], 'bucket built for the current version');
        self::assertSame(0, $census->sitesForMethod('watch')['callers'], 'unsampled pre-state: an honest 0');

        $census->recordFileJson('b.php', self::record(['watch', 'log'], [4, 5], [[], []]));
        self::assertSame(2, $census->sitesForMethod('log')['callers'], 'a late recordFile must not be bucket-hidden');
        self::assertSame(1, $census->sitesForMethod('watch')['callers'], 'a post-bucket token still joins after the bump');
    }

    public function testBucketKeepsBothMatchLegsExact(): void
    {
        // The bucket holds EXACTLY the legs sitesForMethod compared
        // pairwise: ::-tail, shortName, bare; near-misses ('flagged',
        // 'otherFlag') never join; a token whose two legs coincide is
        // walked once (set-keyed, so callers cannot double-count); the
        // needle itself folds bare, matching the old semantics even
        // when the whole spelling lands in a leg (receiver-blind).
        $census = new CallSequenceCensus();
        $census->recordFileJson('b.php', self::record(
            ['A::flag', '\A\flag', 'flagged', 'otherFlag', 'env'],
            [5, 6, 7, 8, 9],
            [[], [], [], [], []],
            5,
            9,
        ));
        self::assertSame(2, $census->sitesForMethod('flag')['callers'], 'both legs land in one bucket');
        self::assertSame(['b.php:5', 'b.php:6'], $census->sitesForMethod('flag')['locations']);
        self::assertSame(1, $census->sitesForMethod('flagged')['callers'], 'no prefix guessing — exact legs only');
        self::assertSame(1, $census->sitesForMethod('env')['callers'],
            'coincident legs dedupe in the set key — the token is walked once');
        self::assertSame(1, $census->sitesForMethod('A::flag')['callers'],
            'the shortName leg compares the whole when no backslash — identical to the old pairwise leg');
    }

    public function testCalleeTokensInReverseIndexReadsOnlyOwnFileTokens(): void
    {
        // noteName maintains the file→token projection; the themed read
        // consults one file's row instead of folding every token (the
        // final sort stays the emission authority, so bytes are the
        // old full-scan's). An unindexed file answers empty, not error.
        $census = new CallSequenceCensus();
        $census->recordFileJson('x.php', self::record(['alpha', 'beta'], [2, 30], [[], []]));
        $census->recordFileJson('y.php', self::record(['beta', 'gamma'], [4, 5], [[], []]));
        self::assertSame(['alpha', 'beta'], $census->calleeTokensIn('x.php', 1, 100));
        self::assertSame(['alpha'], $census->calleeTokensIn('x.php', 1, 10), 'span filter rides the retained lines');
        self::assertSame(['beta'], $census->calleeTokensIn('x.php', 25, 35), 'the window alone, not the file');
        self::assertSame(['beta', 'gamma'], $census->calleeTokensIn('y.php', 1, 100), 'no cross-file leakage');
        self::assertSame([], $census->calleeTokensIn('z.php', 1, 100), 'a never-seen file has an empty reverse row');
    }

    public function testCalleeTokensInOverflowRouteThroughReverseIndex(): void
    {
        // 17th occurrence overflows the per-(token,file) line cap: the
        // reverse-index row must still reach the disclosed over-
        // inclusion arm (overflow counts as INSIDE for theming), even
        // though no retained line sits in the window.
        $census = new CallSequenceCensus();
        $census->recordFileJson('f.php', self::record(
            array_fill(0, 16, 'tick'),
            range(1, 16),
            array_fill(0, 16, []),
            1,
            16,
        ));
        $census->recordFileJson('f.php', self::record(['tick'], [40], [[]], 40, 40));
        self::assertSame(['tick'], $census->calleeTokensIn('f.php', 38, 42),
            'the overflowed sighting joins via the reverse row');
    }

    // ---- eng-24 belt (PERF, zero behavior move): the windowed binary
    // lookup must answer SET-IDENTICALLY to the retired per-token linear
    // scan. The identity is PROVEN, not asserted: the legacy loop is
    // kept verbatim below as a test-local reference reading the SAME
    // internal state through reflection, and the differential walks the
    // whole window grid (mirrors the eng-06 §7 differential methodology).
    // Every fixture shape the step names is in the corpus: a single-line
    // token, duplicate lines (set semantics), unordered ingest, the
    // overflow arm, lines across multiple files, numeric-spelled tokens
    // (array-key normalisation must not turn the emitted list into
    // ints), boundary hits and misses at every retained line, and
    // inverted windows. ----------------------------------------------

    /**
     * The pre-eng-24 linear scan, kept verbatim as the reference oracle:
     * every distinct token of the file walks its retained-line list,
     * overflow still counts as INSIDE, final sort is the emission
     * authority. Reads the census internals through reflection so both
     * sides always observe the identical frozen state.
     *
     * @return list<string>
     */
    private static function legacyCalleeTokensIn(CallSequenceCensus $census, string $file, int $startLine, int $endLine): array
    {
        $nameIndex    = (new \ReflectionProperty(CallSequenceCensus::class, 'nameIndex'))->getValue($census);
        $tokensByFile = (new \ReflectionProperty(CallSequenceCensus::class, 'tokensByFile'))->getValue($census);
        $hits = [];
        foreach ($tokensByFile[$file] ?? [] as $token => $_) {
            $entry  = $nameIndex[$token];
            $member = false;
            foreach ($entry['lines'][$file] ?? [] as $line) {
                if ($line >= $startLine && $line <= $endLine) {
                    $member = true;
                    break;
                }
            }
            if (!$member && isset($entry['overflow'][$file])) {
                $member = true;
            }
            if ($member) {
                $hits[] = (string) $token;
            }
        }
        sort($hits);
        return $hits;
    }

    public function testWindowedLookupIsSetIdenticalToLegacyLinearScan(): void
    {
        $census = new CallSequenceCensus();
        // a.php: unordered ingest (beta before alpha in the record, then
        // alpha again), duplicate lines for beta (7,7 — the set answer
        // mentions beta once), a single-line token (solo), and the
        // overflow arm (17 tick sightings: lines 20..35 retained, 36
        // counted as an unretained INSIDE occurrence).
        $census->recordFileJson('a.php', self::record(['solo'], [25], [[]]));
        $census->recordFileJson('a.php', self::record(['beta', 'alpha'], [10, 3], [[], []], 3, 10));
        $census->recordFileJson('a.php', self::record(['beta', 'beta'], [7, 7], [[], []]));
        $census->recordFileJson('a.php', self::record(['alpha'], [5], [[]]));
        $census->recordFileJson('a.php', self::record(
            array_fill(0, 17, 'tick'),
            range(20, 36),
            array_fill(0, 17, []),
            20,
            36,
        ));
        // b.php: 'alpha' shared across files — each file's lines stay
        // independent, no cross-file leakage either direction.
        $census->recordFileJson('b.php', self::record(['alpha', 'gamma'], [2, 100], [[], []]));
        // c.php: 40 distinct tokens (the binary slice at scale) plus a
        // numeric-spelled name, which PHP key normalisation would fold
        // to an int in any array-keyed set — the legacy scan emitted
        // the (string) cast, so the windowed read must too.
        $names = [];
        $lines = [];
        $args  = [];
        for ($i = 0; $i < 40; $i++) {
            $names[] = sprintf('tok%02d', $i);
            $lines[] = $i + 1;
            $args[]  = [];
        }
        $names[] = '123';
        $lines[] = 41;
        $args[]  = [];
        $census->recordFileJson('c.php', self::record($names, $lines, $args, 1, 41));

        // Boundary lattice: every retained-line edge and its neighbour,
        // so each window opens/closes exactly on, one before, or one
        // after a member line — the grid the mid-bound mutation cannot
        // hide from. Plus inverted windows (the empty-answer arms).
        $edges = [1, 2, 3, 4, 5, 6, 7, 8, 10, 11, 19, 20, 21, 24, 25, 26, 34, 35, 36, 37, 40, 41, 42, 99, 100, 101];
        $files = ['a.php', 'b.php', 'c.php', 'missing.php'];

        $windows = [];
        foreach ($edges as $lo) {
            foreach ($edges as $hi) {
                if ($lo <= $hi) {
                    $windows[] = [$lo, $hi];
                }
            }
        }
        $windows[] = [6, 5];
        $windows[] = [36, 35];
        $windows[] = [100, 2];
        $windows[] = [42, 41];

        foreach ($files as $file) {
            foreach ($windows as [$lo, $hi]) {
                self::assertSame(
                    self::legacyCalleeTokensIn($census, $file, $lo, $hi),
                    $census->calleeTokensIn($file, $lo, $hi),
                    "window [$lo,$hi] of $file: the windowed read must equal the linear scan byte-for-byte",
                );
            }
        }

        // Non-vacuity of the harness itself: the grid really exercises
        // every named shape (a boundary hit, a boundary miss, the
        // overflow arm, the numeric spelling surviving as a STRING).
        // b.php and c.php carry NO overflowed token, so their windows
        // isolate the line arms; a.php's prove the disclosed law that
        // the overflow arm joins unconditionally (tick rides every
        // window of its file, [3,3] and [4,4] alike).
        self::assertSame(['alpha', 'tick'], $census->calleeTokensIn('a.php', 3, 3),
            'boundary hit on alpha, plus the unconditional overflow member');
        self::assertSame(['tick'], $census->calleeTokensIn('a.php', 4, 4),
            'a window between two retained lines: only the overflow arm remains');
        self::assertSame(['alpha'], $census->calleeTokensIn('b.php', 2, 2), 'exact lower-boundary hit');
        self::assertSame([], $census->calleeTokensIn('b.php', 3, 3), 'a window between two retained lines');
        self::assertSame(['tok04'], $census->calleeTokensIn('c.php', 5, 5), 'slice at scale');
        self::assertSame(['tick'], $census->calleeTokensIn('a.php', 36, 36), 'overflow counts INSIDE the theme window');
        self::assertContains('123', $census->calleeTokensIn('c.php', 1, 100));
        self::assertSame(['123'], $census->calleeTokensIn('c.php', 41, 41),
            'the numeric spelling is emitted as a string, never an int key (assertSame is type-strict)');
    }

    public function testWindowedLookupHonoursEmptyRetainedLinesShape(): void
    {
        // The legacy loop carried a `?? []` guard for a (token, file)
        // pair with no retained lines — unreachable through public
        // ingest (the first sighting always retains), but the guard was
        // live behaviour, so the windowed read must match it for the
        // same shape. Crafted in the frozen internals BEFORE any query
        // of the file (the slice is then built cold over the injected
        // state; both sides read the identical row).
        $census = new CallSequenceCensus();
        $census->recordFileJson('e.php', self::record(['real'], [4], [[]]));

        $tokensByFile = new \ReflectionProperty(CallSequenceCensus::class, 'tokensByFile');
        $nameIndex    = new \ReflectionProperty(CallSequenceCensus::class, 'nameIndex');
        $tb = $tokensByFile->getValue($census);
        $tb['e.php']['ghost']        = true;
        $ni                          = $nameIndex->getValue($census);
        $ni['ghost']                 = ['sites' => 0, 'lines' => ['e.php' => []], 'overflow' => []];
        $tokensByFile->setValue($census, $tb);
        $nameIndex->setValue($census, $ni);

        self::assertSame(
            self::legacyCalleeTokensIn($census, 'e.php', 1, 100),
            $census->calleeTokensIn('e.php', 1, 100),
        );
        self::assertSame(['real'], $census->calleeTokensIn('e.php', 1, 100),
            'an empty-retained-lines pair contributes nothing, exactly like the guard');
    }

    public function testWindowedLookupFollowsIngestVersion(): void
    {
        // The stale-memo arm of the roster-S14 discipline on the NEW
        // lazy slice: the first query builds at version N, a late
        // recordFile bumps the version, and the next queries must see
        // both a grown witness for an old token and a brand-new token
        // that post-dates the first build.
        $census = new CallSequenceCensus();
        $census->recordFileJson('a.php', self::record(['log'], [3], [[]]));
        self::assertSame(['log'], $census->calleeTokensIn('a.php', 1, 10), 'slice built for the current version');

        $census->recordFileJson('a.php', self::record(['watch', 'log'], [4, 5], [[], []]));
        self::assertSame(['log', 'watch'], $census->calleeTokensIn('a.php', 1, 10),
            'a late recordFile must not be memo-hidden');
        self::assertSame(['watch'], $census->calleeTokensIn('a.php', 4, 4), 'the rebuilt slice honours per-line windows');
        self::assertSame(['log'], $census->calleeTokensIn('a.php', 5, 5));
    }

    public function testWindowIndexMemoServesRepeatsFromOneBuild(): void
    {
        // The slice is built ONCE per (file, ingest version): the whole
        // point of eng-24 is that the theming lane's per-member queries
        // stop re-walking the file, and the gauge proves the repeat
        // reads are served from memo while the answers stay current.
        $census = new CallSequenceCensus();
        $census->recordFileJson('a.php', self::record(['alpha', 'beta'], [2, 30], [[], []]));
        $census->recordFileJson('b.php', self::record(['gamma'], [5], [[]]));
        self::assertSame(0, $census->lineTokenIndexBuilt(), 'no windowed read, no slice built');

        self::assertSame(['alpha'], $census->calleeTokensIn('a.php', 1, 10));
        self::assertSame(['beta'], $census->calleeTokensIn('a.php', 25, 35));
        self::assertSame(['alpha', 'beta'], $census->calleeTokensIn('a.php', 1, 100));
        self::assertSame(1, $census->lineTokenIndexBuilt(), 'repeat queries of one file at one version build once');

        self::assertSame(['gamma'], $census->calleeTokensIn('b.php', 1, 100));
        self::assertSame(2, $census->lineTokenIndexBuilt(), 'each queried file pays its own build');

        $census->recordFileJson('a.php', self::record(['delta'], [50], [[]]));
        self::assertSame(['delta'], $census->calleeTokensIn('a.php', 45, 55));
        self::assertSame(3, $census->lineTokenIndexBuilt(), 'the ingest bump resets the whole cache');
        self::assertSame(['alpha', 'beta', 'delta'], $census->calleeTokensIn('a.php', 1, 100));
        self::assertSame(['gamma'], $census->calleeTokensIn('b.php', 1, 100));
        self::assertSame(4, $census->lineTokenIndexBuilt(),
            'post-bump, each file rebuilds exactly once more — never per query');
    }
}
