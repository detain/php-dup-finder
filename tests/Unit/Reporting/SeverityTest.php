<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\Severity;

/**
 * Pins for the severity center (php-dup-finder-output-037).
 *
 * The wire-label assertions below repeat the historical inline expressions of
 * SarifReporter/CheckstyleReporter verbatim on purpose: centralizing the
 * labels moved code, it must not move bytes.  Because the expected values are
 * literals independent of Severity, a mapping change goes red here even while
 * the reporters still agree with the center.
 */
final class SeverityTest extends TestCase
{
    public function testSarifLevelRoutesExactnessToHistoricalLabels(): void
    {
        // Pre-centralization SarifReporter:92: $cluster->exact ? 'warning' : 'note'
        self::assertSame('warning', Severity::sarifLevel(true));
        self::assertSame('note', Severity::sarifLevel(false));
    }

    public function testCheckstyleSeverityRoutesExactnessToHistoricalLabels(): void
    {
        // Pre-centralization CheckstyleReporter:41: $cluster->exact ? 'warning' : 'info'
        self::assertSame('warning', Severity::checkstyleSeverity(true));
        self::assertSame('info', Severity::checkstyleSeverity(false));
    }

    public function testSarifRuleDefaultLevelIsTheWarningTier(): void
    {
        // The rule-metadata default pre-centralization was the literal 'warning'.
        self::assertSame('warning', Severity::sarifRuleDefaultLevel());
        // It mirrors the exact tier: a result omitting its level should read
        // like phpdup's strongest class of finding.
        self::assertSame(Severity::sarifLevel(true), Severity::sarifRuleDefaultLevel());
    }

    public function testImpactScaleBoundariesUnchanged(): void
    {
        // Guards the tiers the other consumers (GitLab SAST, Graphviz) read:
        // >100 High, >=50 Medium, >=20 Low, else Info.
        self::assertSame('Info', Severity::forImpact(0));
        self::assertSame('Info', Severity::forImpact(19));
        self::assertSame('Low', Severity::forImpact(20));
        self::assertSame('Low', Severity::forImpact(49));
        self::assertSame('Medium', Severity::forImpact(50));
        self::assertSame('Medium', Severity::forImpact(100));
        self::assertSame('High', Severity::forImpact(101));
    }

    public function testScoreScaleBoundariesAndClampingUnchanged(): void
    {
        // >=0.85 High, >=0.65 Medium, else Low; out-of-range clamped.
        self::assertSame('Low', Severity::forScore(0.0));
        self::assertSame('Low', Severity::forScore(0.649));
        self::assertSame('Medium', Severity::forScore(0.65));
        self::assertSame('Medium', Severity::forScore(0.849));
        self::assertSame('High', Severity::forScore(0.85));
        self::assertSame('High', Severity::forScore(1.0));
        self::assertSame('High', Severity::forScore(1.5));
        self::assertSame('Low', Severity::forScore(-0.5));
    }

    public function testGitlabConfidenceRoutesExactnessToTopTierAndScoresNearDups(): void
    {
        // Pre-centralization GitLabSastReporter:149:
        //   $cluster->exact ? 'High' : Severity::forScore($cluster->confidence)
        // The exact tier takes the literal regardless of the score...
        self::assertSame('High', Severity::gitlabConfidence(true, 0.0));
        self::assertSame('High', Severity::gitlabConfidence(true, 0.4));
        // ...while the near arm is forScore() verbatim, tier for tier.
        self::assertSame('Low', Severity::gitlabConfidence(false, 0.4));
        self::assertSame('Medium', Severity::gitlabConfidence(false, 0.7));
        self::assertSame('High', Severity::gitlabConfidence(false, 0.9));
        foreach ([0.0, 0.649, 0.65, 0.849, 0.85, 1.0] as $score) {
            self::assertSame(Severity::forScore($score), Severity::gitlabConfidence(false, $score));
        }
    }

    /**
     * Grep-parity belt (output-035): the class docblock self-declares that
     * "the consumer roster below is kept in sync with grep -rn 'Severity::'
     * src/Reporting/" — prose alone let it drift to 5 of 7. Pinned here in
     * the PatternRecognizer tag-inventory idiom: parse the roster bullets,
     * re-run the grep over the group dir, and assert the sets are equal.
     */
    public function testDocblockConsumerRosterMatchesSeverityGrep(): void
    {
        $ref = new \ReflectionClass(Severity::class);
        $doc = (string) $ref->getDocComment();

        // Roster lines are " * - `Name` — ..."; the backtick+em-dash anchor
        // keeps prose mentions and the scale bullets out of the capture.
        $this->assertNotFalse(preg_match_all('/^ \* - `([A-Za-z]+)` —/m', $doc, $documented));
        self::assertNotEmpty($documented[1], 'the docblock must carry at least one consumer bullet');

        // The fresh grep: every file in src/Reporting/ referencing Severity::,
        // minus the center itself (its docblock quotes the roster text).
        $consumers = [];
        foreach ((array) glob(dirname(__DIR__, 3) . '/src/Reporting/*.php') as $file) {
            if (basename($file) === 'Severity.php') {
                continue;
            }
            if (preg_match('/\bSeverity::/', (string) file_get_contents($file))) {
                $consumers[] = basename($file, '.php');
            }
        }
        self::assertNotEmpty($consumers, 'a zero-consumer grep means the scan path broke, not that the roster is right');

        $this->assertEqualsCanonicalizing(
            $documented[1],
            $consumers,
            "docblock roster and grep 'Severity::' src/Reporting/ must name the same consumers (output-035)",
        );
    }
}
