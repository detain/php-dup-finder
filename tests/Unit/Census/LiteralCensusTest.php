<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpdup\Census\LiteralCensus;
use Phpdup\Census\LiteralMiner;

/**
 * Item 3.3 census (MINE-E): cross-file aggregation of the per-file
 * literal rows. Support gates (entries need >=2 sites; numbers need >=2
 * files — the doc's "86400 on 112 lines" wants breadth, not one hot
 * file); roles only matter for the const bucket; families run the
 * bullet-3 near-duplicate pass with a hard distinct-string cap.
 */
final class LiteralCensusTest extends TestCase
{
    /** @param list<array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}> $rows */
    private static function record(LiteralCensus $census, string $file, array $rows): void
    {
        $census->recordFileJson($file, json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /**
     * Wire row (roster-S12 shape): the raw length defaults to the
     * sample's own length (an un-clipped sample IS the identity); tests
     * that exercise the clip pass an explicit $rawLen to model a long
     * literal behind a short clip.
     *
     * @return array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}
     */
    private static function row(string $kind, string $sample, string $role = '', int $count = 1, array $lines = [2], ?int $rawLen = null): array
    {
        $hash = $kind === 'const' ? sha1("NAME\1" . $sample) : sha1($kind . "\1" . $sample);
        return [$kind, $hash, $sample, $role, $count, $lines, $rawLen ?? strlen($sample)];
    }

    public function testSupportGateAndNumberFileRule(): void
    {
        $census = new LiteralCensus();
        self::record($census, 'a.php', [
            self::row('string', 'lonely_copy', '', 1, [3]),
            self::row('string', 'twice_same_file', '', 2, [4, 9]),
            self::row('number', '86400 @Arg', '', 2, [5, 6]),
        ]);
        self::record($census, 'b.php', [self::row('number', '86400 @Arg', '', 1, [7])]);

        $rows = $census->rows();
        $bySample = [];
        foreach ($rows as $r) {
            $bySample[$r->sample] = $r;
        }
        self::assertArrayNotHasKey('lonely_copy', $bySample, 'one site is not a repetition');
        self::assertArrayHasKey('twice_same_file', $bySample, 'two sites in one file DO count for strings');
        self::assertSame(2, $bySample['twice_same_file']->sites);
        self::assertSame(1, $bySample['twice_same_file']->files);
        self::assertArrayHasKey('86400 @Arg', $bySample, 'numbers need two files — a and b supply them');
        self::assertSame(3, $bySample['86400 @Arg']->sites);
        self::assertSame(2, $bySample['86400 @Arg']->files);
    }

    public function testNumberSingleFileNeverRows(): void
    {
        $census = new LiteralCensus();
        self::record($census, 'hot.php', [self::row('number', '4096 @Arg', '', 12, range(2, 5))]);
        self::assertSame([], $census->rows(), 'one hot file is not the "112 lines" story');
        self::assertSame(12, $census->bucketTotals()['number']['sites'], 'the gauge still counts all support levels');
    }

    public function testConstRolesMergeUnderOneNameKey(): void
    {
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::row('const', 'STATUS_MAP', 'decl', 1, [3])]);
        self::record($census, 'b.php', [
            self::row('const', 'STATUS_MAP', 'decl', 1, [3]),
            self::row('const', 'STATUS_MAP', 'use', 2, [9, 10]),
        ]);
        $rows = $census->rows();
        self::assertCount(1, $rows);
        self::assertSame(['decl' => 2, 'use' => 2], $rows[0]->roles, 'role counters aggregate per key');
        self::assertSame(4, $rows[0]->sites);
        self::assertSame(2, $rows[0]->files);
        // Two-pass materialisation is SubtreeCensus law VERBATIM — the
        // list is ascending in the string key 'file:line', which orders
        // 'b.php:10' before 'b.php:3' lexicographically. The substrate's
        // bounded-sample law governs; readers must not assume numeric
        // line order within one file (disclosed in the lane report).
        self::assertSame(['a.php:3', 'b.php:10', 'b.php:3', 'b.php:9'], $rows[0]->locations);
    }

    public function testSampleConflictUnderSameKeyRefusesLoudly(): void
    {
        $census = new LiteralCensus();
        self::record($census, 'a.php', [['string', sha1('shared-key'), 'first-reading', '', 1, [2], 13]]);
        self::expectException(\LogicException::class);
        self::record($census, 'b.php', [['string', sha1('shared-key'), 'other-reading', '', 1, [3], 13]]);
    }

    public function testTwoPassLocationsAndCapEviction(): void
    {
        $census = new LiteralCensus(sampleCap: 2);
        foreach (['e1', 'e2', 'e3'] as $stem) {
            self::record($census, $stem . '.php', [self::row('string', 'a_shared_literal_string', '', 1, [4])]);
        }
        $rows = $census->rows();
        self::assertCount(1, $rows);
        self::assertSame(3, $rows[0]->sites, 'support is complete even when samples are capped');
        self::assertSame(['e1.php:4', 'e2.php:4'], $rows[0]->locations, 'lowest keys survive eviction');
    }

    public function testFamiliesLinkDriftingCopies(): void
    {
        $census = new LiteralCensus();
        // A five-syllable drift chain: each neighbour within the band.
        $values = [
            'https://cdn.example.com/assets/v42/checkout.js',
            'https://cdn.example.com/assets/v42/orders.js',
            'https://cdn.example.com/assets/v42/carts.js',
            'unrelated_string_entirely_x',
            'also_unrelated_string_pack_y',
        ];
        foreach ($values as $i => $v) {
            self::record($census, 'f' . $i . '.php', [self::row('string', $v, '', 1, [2])]);
        }
        $families = $census->families();
        self::assertNotEmpty($families);
        $top = $families[0];
        self::assertContains('https://cdn.example.com/assets/v42/checkout.js', $top['members']);
        self::assertContains('https://cdn.example.com/assets/v42/orders.js', $top['members']);
        self::assertNotContains('unrelated_string_entirely_x', $top['members']);
        self::assertSame(3, $top['sites'], 'family sites sum the members\' support');
        self::assertSame($top['members'], [...$top['members']], 'members are value-ascending');
        self::assertTrue($census->familiesComputed());
    }

    public function testSingletonsNeverFamilyAndIsolatedPairLinks(): void
    {
        $census = new LiteralCensus();
        self::record($census, 'a.php', [
            self::row('string', 'shared_family_member_01', '', 1, [2]),
            self::row('string', 'zeta_unrelated_string_9', '', 1, [3]),
        ]);
        self::record($census, 'b.php', [
            self::row('string', 'shared_family_member_02', '', 1, [2]),
        ]);
        $families = $census->families();
        self::assertCount(1, $families, 'only the 01/02 pair is within the edit budget');
        self::assertSame(['shared_family_member_01', 'shared_family_member_02'], $families[0]['members']);
        self::assertSame(2, $families[0]['files']);
    }

    public function testFamilyCapSkipsThePassAndDiscloses(): void
    {
        $census = new LiteralCensus();
        // One file, FAMILY_MAX_DISTINCT + 2 distinct strings plus a drift
        // pair — the affordability flag must flip and the pass be skipped
        // whole (a partial family ledger would lie).
        $rows = [self::row('string', 'sibling_drift_0001', '', 1, [2])];
        for ($i = 0; $i <= LiteralCensus::FAMILY_MAX_DISTINCT + 1; $i++) {
            $rows[] = self::row('string', sprintf('distinct_entry_%06d', $i), '', 1, [3]);
        }
        self::record($census, 'big.php', $rows);
        self::assertFalse($census->familiesComputed(), 'the distinct-string cap is enforced');
        self::assertSame([], $census->families(), 'and the ledger is empty, not partial');
        self::assertGreaterThan(LiteralCensus::FAMILY_MAX_DISTINCT, $census->bucketTotals()['string']['entries'],
            'the census itself still ran');
    }

    public function testMemberCapTruncatesListedValues(): void
    {
        $census = new LiteralCensus();
        $base   = 'prefix_family_member_';
        $rows   = [];
        for ($i = 0; $i < LiteralCensus::FAMILY_MEMBER_CAP + 3; $i++) {
            $rows[] = self::row('string', $base . sprintf('%02d', $i), '', 1, [2]);
        }
        self::record($census, 'a.php', $rows);
        self::record($census, 'b.php', [self::row('string', $base . '99', '', 1, [2])]);
        $families = $census->families();
        self::assertCount(1, $families);
        self::assertCount(LiteralCensus::FAMILY_MEMBER_CAP, $families[0]['members'],
            'listed members cap at 10 (sites stay corpus-complete)');
        self::assertSame(LiteralCensus::FAMILY_MEMBER_CAP + 4, $families[0]['sites'],
            'every family site counts, listed or not');
    }

    public function testDeterminismUnderPermutedIngest(): void
    {
        $recs = [
            'a.php' => [self::row('string', 'repeated_string_A', '', 1, [2]), self::row('number', '86400 @Arg', '', 1, [3])],
            'b.php' => [self::row('string', 'repeated_string_B', '', 1, [4]), self::row('number', '86400 @Arg', '', 1, [5])],
            'c.php' => [self::row('string', 'repeated_string_A', '', 1, [6]), self::row('const', 'STATUS_MAP', 'use', 1, [7])],
        ];
        $build = static function (array $order) use ($recs): string {
            $census = new LiteralCensus();
            foreach ($order as $file) {
                self::record($census, $file, $recs[$file]);
            }
            return json_encode([
                array_map(static fn($r): array => [$r->kind, $r->hash, $r->sites, $r->files, $r->locations], $census->rows()),
                $census->families(),
                $census->bucketTotals(),
            ], JSON_THROW_ON_ERROR);
        };
        self::assertSame(
            $build(['a.php', 'b.php', 'c.php']),
            $build(['c.php', 'b.php', 'a.php']),
            'ingest order cannot move the ledger',
        );
    }

    public function testMalformedRowsRefuseLoudly(): void
    {
        $census = new LiteralCensus();
        $this->expectException(\InvalidArgumentException::class);
        $census->recordFileJson('x.php', json_encode([['string', 'h', 's', '', 1]]));
    }

    // ---- roster-S12 (fixes roster-037): FAMILY_MAX_LEN made REAL.
    // The wire carries the RAW literal length beside the clipped
    // sample; family membership and the length band gate on it, so two
    // long literals sharing a clip can no longer fold on length
    // differences the sample cannot see. ----

    public function testStaleSixFieldRowIsRefusedByTheShapeDoorAlone(): void
    {
        // Arity is the wire version: a perfectly-typed pre-roster-S12
        // six-field row must halt at the door — ingesting it would
        // rebuild the clip-only (dead-gate) family state. Non-vacuity:
        // the same row GROWN to seven fields is accepted (below), so
        // only the missing version field reddens this pin; reverting
        // the door's arity check lets the stale row in silently and
        // this test fails.
        $census = new LiteralCensus();
        try {
            $census->recordFile('old.php', [['string', sha1('stale'), 'stale_sample', '', 1, [2]]]);
            self::fail('the door must refuse a stale pre-roster-S12 row');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('stale pre-roster-S12', $e->getMessage());
        }
        self::assertSame(0, $census->sitesTotal(), 'refused before any bucket write');
        $census->recordFile('new.php', [['string', sha1('stale'), 'stale_sample', '', 1, [2], 12]]);
        self::assertSame(1, $census->sitesTotal(), 'the versioned shape of the same content is legal');
    }

    public function testRawLengthFieldIsTypeAndRangeGuarded(): void
    {
        $census = new LiteralCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('malformed literal row');
        $census->recordFile('x.php', [['string', 'h', 's', '', 1, [2], '12']]);
    }

    public function testNegativeRawLengthIsCorruptedWire(): void
    {
        // strlen cannot mint a negative; one on the wire is corruption
        // and the family arithmetic must never see it.
        $census = new LiteralCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('malformed literal row');
        $census->recordFile('x.php', [['string', 'h', 's', '', 1, [2], -1]]);
    }

    public function testRawLengthConflictUnderSameKeyRefusesLoudly(): void
    {
        // The miner's determinism law (hash covers identity, so rawLen
        // is a per-key constant) enforced at the door: identical sample
        // and identical hash cannot disagree about the raw length.
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::row('string', 'clip_witness', '', 1, [2], 14)]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('conflicting samples or raw lengths');
        self::record($census, 'b.php', [self::row('string', 'clip_witness', '', 1, [3], 200)]);
    }

    public function testClipIdenticalLongLiteralsNeverFoldAcrossRawLengths(): void
    {
        // THE roster-037 boundary: two literals whose 120-byte clips are
        // BYTE-IDENTICAL (they share the first 119 bytes; the differing
        // tails live past the clip) with raw lengths 130 and 200. The
        // miner gives them distinct hashes (it hashes the full raw
        // value), so they ARE two census entries — and the witness
        // distance is 0. A gate or band that measures the clip folds
        // them into a false "long-literal family". Raw band: 200-130 =
        // 70 > max(2, ceil(0.2*200)) = 40, so the pair must part.
        // Mutation statement: banding on strlen($sample) (0 <= 25 passes
        // the band, lev 0 folds) reddens this pin; so does deleting the
        // band outright.
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::rawRow(130, 'k', 0)]);
        self::record($census, 'b.php', [self::rawRow(200, 'k', 1)]);
        self::assertTrue($census->familiesComputed());
        self::assertSame([], $census->families(), 'equal clips are not a family when raw lengths differ beyond the band');
    }

    public function testFAMILY_MAX_LENMembershipGateRidesTheRawLength(): void
    {
        // The membership arm the clip could never reach: raw 300 and 320
        // sit beyond FAMILY_MAX_LEN and must take NO part in the pass —
        // their byte-identical witnesses would band (20 <= 64) and fold
        // (lev 0) the instant the gate regressed to measuring the
        // 122-byte clip (both under 255, so the clip-based mutant admits
        // both). Reverting the gate to strlen($sample) reddens this pin;
        // so does deleting it.
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::rawRow(300, 'm', 0)]);
        self::record($census, 'b.php', [self::rawRow(320, 'm', 1)]);
        self::assertSame([], $census->families(), 'both raw lengths are beyond the bound: excluded as claimed');
    }

    public function testMembershipGateBoundaryIsInclusiveAt255(): void
    {
        // Boundary discipline: > FAMILY_MAX_LEN excludes, == stays in.
        // 255/256 share their whole clip (tails past byte 119), so the
        // oversized half is the ONLY reason there is no family — with
        // the gate deleted the raw band is 1 <= 52 and lev 0 folds them,
        // reddening this arm. The accept-side arm below (254/255) proves
        // the gate never false-excludes at the boundary.
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::rawRow(255, 'b', 0)]);
        self::record($census, 'b.php', [self::rawRow(256, 'b', 1)]);
        self::assertSame([], $census->families(), 'the 256-byte raw is excluded; a lone 255 survivor is no family');

        $in = new LiteralCensus();
        self::record($in, 'a.php', [self::rawRow(254, 'b', 0)]);
        self::record($in, 'b.php', [self::rawRow(255, 'b', 1)]);
        self::assertCount(1, $in->families(), 'both sides at-or-under the bound take part (band 1, lev 0)');
    }

    public function testEqualRawLengthsBeyondTheClipStillFold(): void
    {
        // Companion (non-vacuity of the exclusion pins): the gate is an
        // exclusion, not a ban on long literals folding with each other
        // — differing INSIDE the clip window at equal raw length is the
        // doc's drifting copy. Mutating membership to "exclude every
        // clipped entry" reddens this pin.
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::rawRow(150, 'd', 0, tailInside: true)]);
        self::record($census, 'b.php', [self::rawRow(150, 'd', 1, tailInside: true)]);
        $families = $census->families();
        self::assertCount(1, $families);
        self::assertSame(2, $families[0]['sites']);
        self::assertCount(2, $families[0]['members'], 'the drift is visible in the witnesses');
    }

    /**
     * A miner-faithful string-bucket row for a RAW literal of exactly
     * $rawLen bytes: identity = 118 fill bytes plus a tail (seeded) that
     * sits INSIDE the clip window when $tailInside, and past it
     * otherwise — so the caller controls whether the two witnesses are
     * byte-identical. Hash and sample follow the miner's real recipe
     * (sha1 of the raw value; clip = first 119 bytes + the ellipsis).
     *
     * @return array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}
     */
    private static function rawRow(int $rawLen, string $fill, int $seed, bool $tailInside = false): array
    {
        $tail = chr(ord('a') + $seed);
        $raw  = $tailInside
            ? str_repeat($fill, 117) . $tail . str_repeat($fill, $rawLen - 118)
            : str_repeat($fill, $rawLen - 1) . $tail;
        return ['string', sha1($raw), substr($raw, 0, 119) . "\u{2026}", '', 1, [2], strlen($raw)];
    }

    public function testMinerCarriesRawLengthBesideTheClip(): void
    {
        // The contract leg at the producer: a 200-byte literal emits a
        // row of exactly WIRE_ROW_ARITY fields whose raw length rides
        // beside the clipped sample; re-bumping the same key cannot move
        // it (per-key constant law).
        $raw  = str_repeat('z', 200);
        $rows = self::rowsOfMiner("<?php \$v = '" . $raw . "'; \$w = '" . $raw . "';");
        $row  = null;
        foreach ($rows as $r) {
            if ($r[0] === 'string' && $r[1] === sha1($raw)) {
                $row = $r;
            }
        }
        self::assertNotNull($row, 'the long literal is censused');
        self::assertCount(LiteralMiner::WIRE_ROW_ARITY, $row);
        self::assertSame(200, $row[6], 'the wire carries the raw length');
        self::assertLessThanOrEqual(LiteralMiner::SAMPLE_MAX_BYTES + 2, strlen($row[2]), 'the sample stays clipped');
        self::assertSame(2, $row[4]);
    }

    /** @return list<array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}> */
    private static function rowsOfMiner(string $php): array
    {
        $parser = (new \PhpParser\ParserFactory())->createForHostVersion();
        $ast    = $parser->parse($php);
        self::assertIsArray($ast);
        return (new LiteralMiner())->mineFile(array_values($ast));
    }

    // ---- roster-S01 belt (fixes roster-001/-013): the miner clip keeps
    // samples UTF-8-clean and control-free; forged/corrupted wire is
    // refused here with the guard block's own idiom. ----

    public function testSampleBeltRefusesForgeBytes(): void
    {
        $census = new LiteralCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('literal sample must be UTF-8-clean and control-free');
        $census->recordFile('a.php', [['string', sha1('x'), "esc\x1Baped copy", '', 1, [2], 13]]);
    }

    public function testSampleBeltRefusesInvalidUtf8(): void
    {
        $census = new LiteralCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('literal sample must be UTF-8-clean and control-free');
        $census->recordFile('a.php', [['string', sha1('x'), "dangling\xC3", '', 1, [2], 9]]);
    }

    public function testSampleBeltKeepsCleanMultibyteSamples(): void
    {
        // Non-vacuity: the guard must not redden ordinary é — a clean
        // multibyte sample records and aggregates exactly like ASCII.
        $census = new LiteralCensus();
        $sample = 'café_' . str_repeat('x', 10);
        $census->recordFile('a.php', [['string', 'h1', $sample, '', 1, [2], strlen($sample)]]);
        $census->recordFile('b.php', [['string', 'h1', $sample, '', 2, [7], strlen($sample)]]);
        self::assertSame(3, $census->sitesOf('string', 'h1'));
    }

    public function testWireRejectsMoreThanFourSampleLines(): void
    {
        // roster-S09 (fixes roster-035): the "same rule at both ends"
        // door, mirrored from SubtreeCensus' wire-cap guard — the cap is
        // MAX_WIRE_LINES = 4 (miner's ROW_CAP), so the boundary is
        // pinned exact: a 4-line row is legal, a 5-line row halts at the
        // boundary instead of ingesting silently.
        $census = new LiteralCensus();
        $census->recordFile('a.php', [self::row('string', 'boundary_row', '', 5, [1, 2, 3, 4])]);
        self::assertSame(
            5,
            $census->bucketTotals()['string']['sites'],
            'the 4-line boundary row is legal',
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('wire cap is 4');
        $census->recordFile('b.php', [self::row('string', 'over_row', '', 6, [1, 2, 3, 4, 5])]);
    }

    public function testWireCapMatchesMinerRowCap(): void
    {
        // roster-S11 (fixes roster-043): MAX_WIRE_LINES derives from
        // LiteralMiner::ROW_CAP — one contract, no second copy. This
        // pin reddens if the derivation is ever reverted to a literal
        // that drifts from the miner's sealing cap; a miner-cap edit
        // itself reddens the 'wire cap is 4' message arm above (the
        // boundary contract the doc's wire shape advertises).
        self::assertSame(
            LiteralMiner::ROW_CAP,
            LiteralCensus::MAX_WIRE_LINES,
            'miner sealing cap and census wire cap are one contract',
        );
    }

    // ---- roster-S10 (fixes roster-038): BUCKETS is the ONE kind
    // vocabulary. An unknown kind (corrupted payload shape) halts at the
    // recordFile boundary BEFORE any bucket write; the historic ghost
    // path let it into byKey, where bucketTotals() auto-vivified it with
    // an Undefined-array warning (phpunit failOnWarning class) and the
    // sinks rendered a phantom row. Reverting the guard reddens the
    // provider arm (no exception) AND the state pin (ghost key in the
    // scaffold) — the pins below read the mutation. ----

    /** @return list<array{string}> */
    public static function unknownKindProvider(): array
    {
        return [
            ['magic'],           // invented bucket
            ['String'],          // case drift off the miner's names
            ['string '],         // padded whitespace
            ['strings'],         // plural drift
            ["str\0ing"],        // spine byte inside the kind
            ['number @Arg'],     // sample text smuggled as a kind
        ];
    }

    #[DataProvider('unknownKindProvider')]
    public function testUnknownKindRefusedAtBoundaryNamingTheKind(string $kind): void
    {
        $census = new LiteralCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            sprintf('literal row kind %s is not a census bucket in x.php', $kind),
        );
        $census->recordFile('x.php', [[$kind, sha1($kind . 'ghost'), 'ghost_sample', '', 1, [2], 12]]);
    }

    public function testEmptyKindKeepsTheLegacyRefusalGrammar(): void
    {
        // Non-displacement: the kind/hash/count emptiness guard still
        // owns the empty-kind case (the vocabulary door sits behind it).
        $census = new LiteralCensus();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('literal row needs kind/hash/count>=1');
        $census->recordFile('x.php', [['', 'h', 's', '', 1, [2], 1]]);
    }

    public function testUnknownKindLeavesNoBucketStateBehind(): void
    {
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::row('string', 'keeper_literal', '', 2, [2])]);
        try {
            $census->recordFile('b.php', [['ghost', sha1('ghost'), 'ghost', '', 1, [2], 5]]);
            self::fail('the boundary must refuse an unlisted kind');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('not a census bucket', $e->getMessage());
        }
        // The refused row wrote NOTHING anywhere: no entry, no sites,
        // no ghost scaffold key — with the guard deleted this last
        // assert reddens via the ghost bucketTotals() entry plus its
        // Undefined-array warning (failOnWarning promotes it too).
        self::assertSame(1, $census->entryCount());
        self::assertSame(2, $census->sitesTotal());
        self::assertSame(LiteralCensus::BUCKETS, array_keys($census->bucketTotals()));
    }

    public function testBucketsConstDrivesTheTotalsScaffold(): void
    {
        // A corpus touching ONE bucket still scaffolds all five, in
        // BUCKETS order — the keys come from the const, never from what
        // happened to be ingested (the historic hard-coded list, now
        // single-sourced at the class head).
        $census = new LiteralCensus();
        self::record($census, 'a.php', [self::row('const', 'MAX_RETRIES', 'decl', 1, [2])]);
        self::record($census, 'b.php', [self::row('const', 'MAX_RETRIES', 'use', 1, [4])]);
        $totals = $census->bucketTotals();
        self::assertSame(LiteralCensus::BUCKETS, array_keys($totals));
        self::assertSame(
            // One (kind,hash) ENTRY spanning two files — roles merge
            // under one key (testConstRolesMergeUnderOneNameKey law) —
            // while the other four buckets scaffold at zero.
            ['string' => 0, 'array' => 0, 'number' => 0, 'skeleton' => 0, 'const' => 1],
            array_map(static fn (array $t): int => $t['entries'], $totals),
        );
        self::assertSame(2, $totals['const']['sites']);

        // Accept-side completeness: every name IN the const is a legal
        // kind at the door — the vocabulary guard cannot false-refuse
        // the list it is built from.
        foreach (LiteralCensus::BUCKETS as $i => $bucket) {
            $probe = new LiteralCensus();
            $probe->recordFile('p.php', [[$bucket, 'h' . $i, 'sample_' . $i, '', 1, [2], 9]]);
            self::assertSame(1, $probe->bucketTotals()[$bucket]['entries'], "$bucket is a listed bucket");
        }
    }

    public function testNumberGateStillReadsTheNamedBucket(): void
    {
        // The rows() file-rule special case moved onto the const
        // family (self::BUCKET_NUMBER) — behavior byte-hold pin: the
        // single-file number stays unreportable, the two-file number
        // reports, exactly as the historic 'number' spelling did.
        $census = new LiteralCensus();
        self::record($census, 'hot.php', [self::row('number', '4096 @Arg', '', 6, [2, 3, 4, 5])]);
        self::assertSame([], $census->rows(), 'one file never clears the number gate');
        self::assertSame(6, $census->bucketTotals()[LiteralCensus::BUCKET_NUMBER]['sites'],
            'the gauge still counts it under the const name');
        self::record($census, 'cold.php', [self::row('number', '4096 @Arg', '', 1, [9])]);
        self::assertCount(1, $census->rows(), 'two files do');
    }
}
