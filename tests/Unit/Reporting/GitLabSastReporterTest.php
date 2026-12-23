<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Cli\Config;
use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\AstParser;
use Phpdup\Reporting\GitLabSastReporter;
use Phpdup\Reporting\Report;
use Phpdup\Reporting\Severity;
use Phpdup\Reporting\ScanWindow;
use Phpdup\Util\LineRange;

final class GitLabSastReporterTest extends TestCase
{
    /** Epoch 1779700000 == 2026-05-25T09:06:40 (fixed test clock). */
    private const CLOCK = 1_779_700_000.0;

    /**
     * once-S02 (once-007): the 15.0.7 schema date_time pattern — naive
     * UTC, seconds only; no 'Z' designator, no fractional tail.
     */
    private const SCHEMA_DATE_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/';

    public function testEmptyReportProducesValidSkeleton(): void
    {
        $payload = (new GitLabSastReporter())->build(
            new Report(0, 0, 0, [], Config::defaults([])),
        );
        $this->assertSame(GitLabSastReporter::SCHEMA_VERSION, $payload['version']);
        $this->assertSame('phpdup', $payload['scan']['scanner']['id']);
        $this->assertSame('sast', $payload['scan']['type']);
        $this->assertSame([], $payload['vulnerabilities']);
    }

    /**
     * once-S02: with a measured window present the build path never reads
     * the clock, so two builds over the identical Report are byte-identical
     * (the window-less fallback DOES read time() once — that required-keys
     * convention is pinned separately below).
     */
    public function testTwoBuildsOfIdenticalWindowedReportAreByteIdentical(): void
    {
        $reporter = new GitLabSastReporter();
        // output-S56b: hand-built synthetic clusters replace the sql
        // fixture pipeline; the window is set directly (no pipeline).
        $report   = new Report(2, 5, 0, $this->syntheticClusters(), Config::defaults([]),
            scanWindow: new ScanWindow(self::CLOCK, self::CLOCK + 2.5));

        $first  = (string) json_encode($reporter->build($report), JSON_PRETTY_PRINT);
        $second = (string) json_encode($reporter->build($report), JSON_PRETTY_PRINT);

        $this->assertNotSame('', $first, 'payload sanity — a false json_encode must not vacuate the equality');
        $this->assertSame($first, $second, 'same Report in, same bytes out (window present: no wall clock in the build path)');
    }

    /**
     * once-S02 (once-008): the schema marks start_time/end_time REQUIRED,
     * so a window-less Report still emits BOTH keys via the documented
     * time() fallback — present, schema-shaped, and backed by one shared
     * clock read (identical legs, never a fabricated non-zero span).
     */
    public function testWindowlessReportStillEmitsRequiredTimestampPair(): void
    {
        $before  = time();
        $payload = (new GitLabSastReporter())->build(
            new Report(0, 0, 0, [], Config::defaults([])),
        );
        $after = time();

        $this->assertArrayHasKey('start_time', $payload['scan'],
            'the schema requires the pair — a window-less run must still carry it');
        $this->assertArrayHasKey('end_time', $payload['scan']);
        $this->assertMatchesRegularExpression(self::SCHEMA_DATE_TIME, (string) $payload['scan']['start_time']);
        $this->assertMatchesRegularExpression(self::SCHEMA_DATE_TIME, (string) $payload['scan']['end_time']);
        $this->assertSame($payload['scan']['start_time'], $payload['scan']['end_time'],
            'one fallback clock read backs both legs — presence without an implied duration');

        $emitted = (int) strtotime((string) $payload['scan']['start_time'] . ' UTC');
        $this->assertGreaterThanOrEqual($before, $emitted, 'fallback is the generation instant, not a stale constant');
        $this->assertLessThanOrEqual($after, $emitted);
    }

    /**
     * once-S02 (once-007): when a window IS present the timestamps match
     * the schema's naive-UTC seconds-only pattern. Values derive from the
     * fixed test clock, proving determinism end-to-end, and the 2.5s tail
     * floor-ed to `:42` proves whole-second truncation (never rounding
     * an instant into a later second).
     */
    public function testScanTimestampsMatchSchemaDateTimeForm(): void
    {
        $report  = $this->reportWithWindow(new ScanWindow(self::CLOCK, self::CLOCK + 2.5));
        $payload = (new GitLabSastReporter())->build($report);

        $this->assertSame('2026-05-25T09:06:40', $payload['scan']['start_time']);
        $this->assertSame('2026-05-25T09:06:42', $payload['scan']['end_time']);
        $this->assertMatchesRegularExpression(self::SCHEMA_DATE_TIME, (string) $payload['scan']['start_time']);
        $this->assertMatchesRegularExpression(self::SCHEMA_DATE_TIME, (string) $payload['scan']['end_time']);
    }

    /**
     * once-S02 (once-007) at whole-second resolution: a >=1s window prints
     * distinct seconds; anything shorter — zero or 1µs — prints equal legs
     * because the schema pattern admits no fraction (the once-S59 µs-
     * survival arms tested precision the validator rejects; retired as a
     * disclosed loss).
     */
    public function testSubSecondWindowsCollapseToEqualSeconds(): void
    {
        $zero = (new GitLabSastReporter())->build(
            $this->reportWithWindow(new ScanWindow(self::CLOCK, self::CLOCK)),
        );
        $this->assertSame('2026-05-25T09:06:40', $zero['scan']['start_time']);
        $this->assertSame($zero['scan']['start_time'], $zero['scan']['end_time'],
            'a truly zero-duration window is the one case start == end by measurement');

        $micro = (new GitLabSastReporter())->build(
            $this->reportWithWindow(new ScanWindow(self::CLOCK, self::CLOCK + 0.000_001)),
        );
        $this->assertSame($micro['scan']['start_time'], $micro['scan']['end_time'],
            'sub-second detail is schema-inexpressible: both instants floor into the same second');

        $span = (new GitLabSastReporter())->build(
            $this->reportWithWindow(new ScanWindow(self::CLOCK, self::CLOCK + 2.5)),
        );
        $this->assertNotSame($span['scan']['start_time'], $span['scan']['end_time'],
            'a >=1s window still prints distinct seconds (2.5s spans :40 into :42)');
    }

    public function testRejectsWindowEndingBeforeItStarted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ScanWindow(2.0, 1.0);
    }

    /**
     * output-S22 (php-dup-finder-output-018): the pipeline-running leg
     * (once-S59 run-stamps-window contract) moved VERBATIM to
     * tests/Integration/GitLabSastSinkTest.php — unit reporter tests build
     * synthetic Reports, they do not run the Pipeline. The windowed-payload
     * legs above stay rooted on a synthetic Report with Report::scanWindow
     * set directly, so the schema-form/timestamp-pair behavior split across
     * the two suites loses nothing.
     */
    private function reportWithWindow(?ScanWindow $window): Report
    {
        return new Report(0, 0, 0, [], Config::defaults([]), scanWindow: $window);
    }

    /**
     * output-S56b (was testFixtureReportEmitsVulnerabilityPerMember): the
     * re-derived member count and the membership-only vectors of the
     * fixture era are replaced by exact per-entry pins over the synthetic
     * clusters — five member slots, severity tier per impact
     * (120 > 100 High; 30 >= 20 Low — Severity::forImpact), confidence
     * tier per exact/score (exact 'High'; 0.7 >= 0.65 Medium —
     * Severity::gitlabConfidence over forScore), and the id/location/range
     * projection.
     */
    public function testSyntheticReportEmitsVulnerabilityPerMember(): void
    {
        $payload = (new GitLabSastReporter())->build(
            new Report(2, 5, 0, $this->syntheticClusters(), Config::defaults([])),
        );

        $vulns = $payload['vulnerabilities'];
        $this->assertCount(5, $vulns);
        $this->assertSame(['High', 'High', 'Low', 'Low', 'Low'], array_column($vulns, 'severity'));
        $this->assertSame(['High', 'High', 'Medium', 'Medium', 'Medium'], array_column($vulns, 'confidence'));
        $this->assertSame('F0000000000000071::M71a', $vulns[0]['id']);
        $this->assertSame('/phpdup-syn/alpha.php', $vulns[0]['location']['file']);
        $this->assertSame([11, 21, 31, 41, 51], array_column(array_column($vulns, 'location'), 'start_line'));
        $this->assertSame([15, 25, 35, 45, 55], array_column(array_column($vulns, 'location'), 'end_line'));
    }

    /**
     * output-036: the confidence leg routes through the venue's per-format
     * router — Severity::gitlabConfidence(exact, confidence) — no longer an
     * inlined literal at the call site. Observable router semantics: an
     * exact cluster with a low score still reads 'High' (the top tier is
     * exactness-driven), while the near arm is graded by score, matching
     * the router tier for tier.
     */
    public function testConfidenceLegRoutesThroughTheSeverityVenue(): void
    {
        $stmts  = (new AstParser())->parseCode('<?php $x;');
        $member = static function (string $id) use ($stmts): Block {
            $b = new Block(
                file: '/phpdup-syn/' . $id . '.php',
                range: new LineRange(1, 5),
                kind: 'function',
                namespace: null, class: null, name: $id,
                ast: $stmts[0],
            );
            $b->id = $id;
            return $b;
        };

        $exactLow = new Cluster('F00000000000000AA', [$member('Ma')], 1.0, true);
        $exactLow->impact = 10; // confidence stays at the 0.0 default

        $nearLow = new Cluster('F00000000000000BB', [$member('Mb')], 0.5, false);
        $nearLow->impact     = 10;
        $nearLow->confidence = 0.4;

        $payload = (new GitLabSastReporter())->build(
            new Report(2, 2, 0, [$exactLow, $nearLow], Config::defaults([])),
        );

        $emitted = array_column($payload['vulnerabilities'], 'confidence');
        $this->assertSame('High', $emitted[0],
            'exactness takes the top tier even when the score says otherwise — router semantics, not a raw forScore pass');
        $this->assertSame('Low', $emitted[1],
            'the near arm is graded by score through the venue');
        $this->assertSame(
            [Severity::gitlabConfidence(true, 0.0), Severity::gitlabConfidence(false, 0.4)],
            $emitted,
        );
    }

    /**
     * once-S76 (once-149): `location.file` is the SAST fingerprint arm GitLab
     * derives its cross-run issue-matching key from, so the CsvReporter
     * defuser must NOT touch it. Every `=`/`+`/`-`/`@` (and raw \t / \r /
     * space-then-lead) scanned path survives byte-faithful — no leading `'`.
     *
     * @dataProvider formulaLeadPaths
     */
    public function testFormulaLeadPathsEmitRawLocationFile(string $path): void
    {
        $payload = (new GitLabSastReporter())->build(
            new Report(1, 1, 0, [$this->leadCluster('M1', $path)], Config::defaults([])),
        );

        $this->assertSame($path, $payload['vulnerabilities'][0]['location']['file'],
            'fingerprint arm stays raw — a defused path re-keys the finding and points at a file that does not exist');
    }

    /** @return list<array{string}> */
    public static function formulaLeadPaths(): array
    {
        return [
            ['=phpdup/evil.php'],
            ['+phpdup/evil.php'],
            ['-phpdup/evil.php'],
            ['@phpdup/evil.php'],
            ["\tphpdup/evil.php"],
            ["\rphpdup/evil.php"],
            [' =phpdup/evil.php'],
        ];
    }

    /**
     * once-S76 (once-149) cross-run matching: two builds over one Report
     * carrying formula-lead paths project identical identity bytes, and those
     * bytes equal the raw scanned paths — the property that lets GitLab match
     * the same finding on the next scan (a defused arm would still be stable
     * in isolation but would key against a path the repo never has).
     */
    public function testIdentityArmsIdempotentAcrossRuns(): void
    {
        $reporter = new GitLabSastReporter();
        $cluster  = $this->leadCluster('Ma', '=phpdup/a.php', 'Mb', '+phpdup/b.php');
        $report   = new Report(2, 2, 0, [$cluster], Config::defaults([]),
            scanWindow: new ScanWindow(self::CLOCK, self::CLOCK + 1));

        $projection = static function (array $payload): array {
            return array_map(
                static fn (array $v): array => [
                    'id'   => $v['id'],
                    'file' => $v['location']['file'],
                    'hash' => $v['identifiers'][1]['value'],
                ],
                $payload['vulnerabilities'],
            );
        };

        $first  = $projection($reporter->build($report));
        $second = $projection($reporter->build($report));

        $this->assertSame($first, $second, 'identity arms are run-stable (the cross-run match key cannot drift)');
        $this->assertSame(['=phpdup/a.php', '+phpdup/b.php'], array_column($first, 'file'),
            'the stable bytes are the raw scanned paths, never a defused rendering');
    }

    /**
     * once-S76 (once-149) balance: the fix shrinks the defuser to the DISPLAY
     * legs only. message (cluster-id leg) and description (signature leg)
     * still route formula-lead text through CsvReporter::defuseFormula, so the
     * once-064 CSV-injection posture survives where it actually belongs —
     * while the raw-path identity leg does not.
     */
    public function testDisplayLegsStillDefuseFormulaLeadText(): void
    {
        $member = new Block(
            file: 'src/Good.php', range: new LineRange(1, 2), kind: 'function',
            namespace: null, class: null, name: 'm',
            ast: (new AstParser())->parseCode('<?php $x;')[0],
        );
        $member->id = 'M1';

        $cluster = new Cluster('=F000000000000007', [$member], 1.0, true);
        $cluster->signature = '=extract();';

        $payload = (new GitLabSastReporter())->build(
            new Report(1, 1, 0, [$cluster], Config::defaults([])),
        );

        $vuln = $payload['vulnerabilities'][0];
        $this->assertStringContainsString("'=", (string) $vuln['message'],
            'cluster-id display leg still defuses');
        $this->assertStringContainsString("'=", (string) $vuln['description'],
            'signature display leg still defuses');
        $this->assertSame('src/Good.php', $vuln['location']['file'],
            '...while the raw path identity leg stays byte-faithful');
    }

    /**
     * Carrier for the formula-lead arms: a one- or two-member cluster whose
     * member paths carry the defuser's lead bytes verbatim.
     *
     * @return Cluster
     */
    private function leadCluster(string ...$idFile): Cluster
    {
        $stmts  = (new AstParser())->parseCode('<?php $x;');
        $member = static function (string $id, string $file) use ($stmts): Block {
            $b = new Block(
                file: $file,
                range: new LineRange(3, 7),
                kind: 'function',
                namespace: null, class: null, name: $id,
                ast: $stmts[0],
            );
            $b->id = $id;
            return $b;
        };

        $members = [];
        for ($i = 0; $i < count($idFile); $i += 2) {
            $members[] = $member($idFile[$i], $idFile[$i + 1]);
        }

        $cluster = new Cluster('F0000000000000099', $members, 1.0, true);
        $cluster->impact = 50;
        return $cluster;
    }

    /**
     * Hand-built carrier for the retired sql-fixture pipeline report.
     * Every vector pinned in the tests above derives from these exact
     * numbers: F…071 exact, impact 120, 2 members (ranges 11-15, 21-25);
     * F…072 near at similarity 0.72 / confidence 0.7, impact 30, 3 members
     * (ranges 31-35, 41-45, 51-55).
     *
     * @return list<Cluster>
     */
    private function syntheticClusters(): array
    {
        $stmts  = (new AstParser())->parseCode('<?php $x;');
        $member = static function (string $id, string $file, int $start) use ($stmts): Block {
            $b = new Block(
                file: $file,
                range: new LineRange($start, $start + 4),
                kind: 'function',
                namespace: null, class: null, name: $id,
                ast: $stmts[0],
            );
            $b->id = $id;
            return $b;
        };

        $high = new Cluster('F0000000000000071', [
            $member('M71a', '/phpdup-syn/alpha.php', 11),
            $member('M71b', '/phpdup-syn/beta.php', 21),
        ], 1.0, true);
        $high->impact = 120;

        $near = new Cluster('F0000000000000072', [
            $member('M72a', '/phpdup-syn/gamma.php', 31),
            $member('M72b', '/phpdup-syn/delta.php', 41),
            $member('M72c', '/phpdup-syn/epsilon.php', 51),
        ], 0.72, false);
        $near->impact      = 30;
        $near->confidence  = 0.7;

        return [$high, $near];
    }
}
