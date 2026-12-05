<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Census;

use PHPUnit\Framework\TestCase;
use Phpdup\Census\LiteralCensus;
use Phpdup\Cli\Config;
use Phpdup\Reporting\AuditMdReporter;
use Phpdup\Reporting\JsonReporter;
use Phpdup\Reporting\Report;

/**
 * roster-S13 (fixes roster-018): LiteralCensus::families() memoises
 * behind the ingest-version guard, the shape copied VERBATIM from
 * roster-S14's '## reuse' block (reviews/exec/roster-S14.impl.md) —
 * one private $ingestVersion bumped as the FIRST statement of the one
 * ingest door, one (memo, version) slot pair for the single derived
 * view, a per-instance familiesConstructed() seam gauge, no trait, no
 * static.
 *
 * Pins, mirroring the S14 roster:
 *  - memo-hit: re-calls of families() at one ingest version return the
 *    identical list and the seam gauge stays flat (N calls, one build);
 *  - stale-arm: any recordFile()/recordFileJson() after a read bumps
 *    the version so the next families() reflects the new ingest
 *    (deleting the bump reddens these arms — proven by mutation in the
 *    step impl);
 *  - mid-payload throw: a row refusal deep in the payload leaves the
 *    earlier rows applied AND the memo deadened (first-statement bump);
 *  - cap breach: the unaffordable empty answer memoises without ever
 *    running the quadratic pass (gauge stays 0);
 *  - per-instance: two censuses hold independent memos and counters;
 *  - payoff: the two production read sites (JsonReporter's family key,
 *    AuditMdReporter's literal section) together pay one triangle set
 *    per shared census, not one per read;
 *  - the acceptance-2 prefilter witness: the band unions pairs at
 *    distance up to max(2, floor(0.2*minLen)) — a 27/32-byte straddle
 *    IS a family today, so an intdiv(strlen,4) ±1-bucket prefilter is
 *    NOT union-preserving and was skipped (derivation in impl.md).
 */
final class LiteralCensusFamiliesMemoTest extends TestCase
{
    /** @param list<array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}> $rows */
    private static function record(LiteralCensus $census, string $file, array $rows): void
    {
        $census->recordFileJson($file, json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /**
     * Wire row (roster-S12 shape), same helper idiom as LiteralCensusTest:
     * the raw length defaults to the sample's own length.
     *
     * @return array{0:string,1:string,2:string,3:string,4:int,5:list<int>,6:int}
     */
    private static function row(string $sample, int $count = 1, array $lines = [2], ?int $rawLen = null): array
    {
        return ['string', sha1('string' . "\1" . $sample), $sample, '', $count, $lines, $rawLen ?? strlen($sample)];
    }

    /** A small corpus with one genuine drifting family plus noise. */
    private static function familyCensus(): LiteralCensus
    {
        $census = new LiteralCensus();
        self::record($census, 'f0.php', [self::row('https://cdn.example.com/assets/v42/checkout.js')]);
        self::record($census, 'f1.php', [self::row('https://cdn.example.com/assets/v42/orders.js')]);
        self::record($census, 'f2.php', [self::row('unrelated_string_entirely_x')]);
        return $census;
    }

    public function testFamiliesMemoHitReturnsIdenticalListAndBuildsOnce(): void
    {
        $census = self::familyCensus();

        $first = $census->families();
        self::assertNotEmpty($first, 'pre-state: the drift pair is a family');
        self::assertSame(1, $census->familiesConstructed(), 'first read runs the pass once');

        $again  = $census->families();
        $again2 = $census->families();
        // Value-identity: the family rows are plain arrays, so the memo
        // story is told by `===` plus the flat seam (S14's object-
        // identity note, adapted to the array view).
        self::assertSame($first, $again, 'memo hit returns the identical list');
        self::assertSame($first, $again2);
        self::assertSame(1, $census->familiesConstructed(), 'N families() calls at one version build once');
    }

    public function testStaleArmLateRecordFileReflectedInFamilies(): void
    {
        $census = self::familyCensus();
        $before = $census->families();
        self::assertCount(1, $before);
        self::assertCount(2, $before[0]['members'], 'pre-state: two-member drift family');

        // A late third copy of the allow-list: the memo must not hide it.
        self::record($census, 'f3.php', [self::row('https://cdn.example.com/assets/v42/ordersx.js')]);

        $after = $census->families();
        self::assertSame(2, $census->familiesConstructed(), 'the bump forces exactly one rebuild');
        self::assertCount(1, $after);
        self::assertContains('https://cdn.example.com/assets/v42/ordersx.js', $after[0]['members'], 'a late recordFile must not be memo-hidden');
        self::assertCount(3, $after[0]['members']);
    }

    public function testRecordFileJsonInvalidatesByDelegation(): void
    {
        $census = self::familyCensus();
        self::assertCount(2, $census->families()[0]['members']);

        self::record($census, 'f9.php', [self::row('https://cdn.example.com/assets/v42/ordersx.js')]);

        self::assertCount(3, $census->families()[0]['members'], 'the JSON door bumps through its delegation');
        self::assertSame(2, $census->familiesConstructed());
    }

    public function testMidPayloadThrowStillDeadensTheMemo(): void
    {
        $census = self::familyCensus();
        $before = $census->families();
        self::assertCount(2, $before[0]['members']);

        // First row applies (partial ingest), second row is malformed —
        // the throw must NOT leave a pristine memo standing over the
        // half-ingested state (the S14 first-bump posture).
        try {
            self::record($census, 'f4.php', [
                self::row('https://cdn.example.com/assets/v42/ordersx.js'),
                ['string', 'h', 's', 'r', 'not-an-int', [], 3],
            ]);
            self::fail('expected the malformed-row refusal');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $after = $census->families();
        self::assertSame(2, $census->familiesConstructed(), 'the partial ingest already deadened the memo (bump is first)');
        self::assertContains('https://cdn.example.com/assets/v42/ordersx.js', $after[0]['members'], 'the applied rows are visible; nothing stale is served');
    }

    public function testCapBreachedCorpusMemoisesEmptyWithoutTriangle(): void
    {
        $census = new LiteralCensus();
        $rows   = [];
        for ($i = 0; $i <= LiteralCensus::FAMILY_MAX_DISTINCT; $i++) {
            $rows[] = self::row('distinct_value_' . $i);
        }
        self::record($census, 'dense.php', $rows);

        self::assertFalse($census->familiesComputed(), 'the distinct-string cap is breached');
        self::assertSame([], $census->families());
        self::assertSame([], $census->families(), 're-calls stay empty...');
        self::assertSame(0, $census->familiesConstructed(), '...with zero triangles paid (the skip memoises too)');
    }

    public function testMemoIsPerInstanceNotProcessWide(): void
    {
        $a = self::familyCensus();
        $b = new LiteralCensus();
        self::record($b, 'z0.php', [self::row('solo_literal_alpha')]);

        self::assertCount(1, $a->families(), 'instance A computed its drift family');
        self::assertSame([], $b->families(), 'instance B cannot see instance A ingest (single entry: no family)');
        self::assertSame(1, $a->familiesConstructed(), 'the seam gauge is per instance, never a static');
        self::assertSame(1, $b->familiesConstructed());
    }

    public function testBothReporterSitesShareOneTrianglePerRun(): void
    {
        // The plan's payoff: JsonReporter.php `families` key +
        // AuditMdReporter.php literal section read the SAME census
        // instance per run (ReportStage threads one object). Pre-S13
        // each call recomputed; now the run pays one triangle set.
        $census = self::familyCensus();
        $report = new Report(
            files: 3, blocks: 0, parseErrors: 0, clusters: [],
            config: Config::defaults(['/nowhere']),
            literalCensus: $census,
        );

        $json = (new JsonReporter())->build($report);
        self::assertSame(1, $census->familiesConstructed(), 'JsonReporter pays the one triangle');
        self::assertArrayHasKey('families', $json['summary']['literal_census']);

        $md = (new AuditMdReporter())->build($report);
        self::assertSame(1, $census->familiesConstructed(), 'AuditMdReporter rides the memo — one pass serves both sites');
        self::assertStringContainsString('literal families (shared roots): 1', $md);
    }

    public function testPrefilterWitnessStraddlingPairUnitesToday(): void
    {
        // Acceptance-2 falsification witness (impl.md carries the
        // derivation): the union threshold is max(2, floor(0.2*minLen)),
        // not a constant 3, so eligible length differences reach 5+
        // once minLen >= 25 — and a 5-byte difference at a 3-mod-4
        // residue lands TWO intdiv(strlen,4) buckets apart. This pair
        // IS a family today; an ±1-bucket prefilter would silently drop
        // it, which is why the prefilter was NOT implemented.
        $short = 'abcdefghijklmnopqrstuvwxyz' . 'a'; // 27 bytes
        $long  = $short . 'cdefg';                    // 32 bytes
        self::assertSame(27, strlen($short));
        self::assertSame(32, strlen($long));
        self::assertSame(5, levenshtein($short, $long), 'five pure insertions, and the length gap proves minimality');

        $census = new LiteralCensus();
        self::record($census, 'p0.php', [self::row($short)]);
        self::record($census, 'p1.php', [self::row($long)]);

        $families = $census->families();
        self::assertCount(1, $families, 'the straddle pair unites under the current band');
        self::assertSame([$short, $long], $families[0]['members']);
        self::assertGreaterThan(1, abs(intdiv(strlen($short), 4) - intdiv(strlen($long), 4)), 'the two buckets are NOT adjacent — the ±1 window would have cut this family');
    }
}
