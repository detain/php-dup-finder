<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\ClusterHistoryAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * Item 4.2 — the pure verdict law.
 *
 * classify() is the whole taxonomy of the history leg with git removed:
 * recent_lone_fix > recently_diverged > in_sync > long_drifted, and
 * unmeasurable whenever the answer would be a guess. Every branch here
 * is a promise the JSON sidecar makes to report consumers, so each gets
 * a pin — including the degraded (log-less) mode, which may report dates
 * but must never fabricate a lone-commit claim.
 */
final class ClusterHistoryClassifyTest extends TestCase
{
    private const CUTOFF = 1_600_000_000;

    /**
     * @param list<array{file?: string, last: array{sha: string, time: int, msg: string}|null, lone: array{sha: string, time: int, subject: string, fix: bool}|null}> $members
     * @return array{verdict: string, reason: string|null}
     */
    private function verdict(array $members, bool $logAvailable = true, bool $activity = true): array
    {
        $times = [];
        foreach ($members as $member) {
            $times[] = $member['last']['time'] ?? null;
        }
        return ClusterHistoryAnalyzer::classify(
            ['members' => $members, 'activity' => $activity],
            $logAvailable,
            $times,
            self::CUTOFF,
        );
    }

    private static function last(string $sha = 'aa', int $time = 1_700_000_000): array
    {
        return ['sha' => $sha, 'time' => $time, 'msg' => 'm'];
    }

    public function testUncommittedMemberIsUnmeasurableNotAGuess(): void
    {
        $got = $this->verdict([
            ['last' => self::last(), 'lone' => null],
            ['last' => null, 'lone' => null],
        ]);
        self::assertSame('unmeasurable', $got['verdict']);
        self::assertSame('uncommitted_member', $got['reason']);
    }

    public function testNoWindowActivityIsLongDrifted(): void
    {
        $got = $this->verdict([
            ['last' => self::last('aa', 1_000_000_000), 'lone' => null],
            ['last' => self::last('bb', 1_100_000_000), 'lone' => null],
        ], activity: false);
        self::assertSame('long_drifted', $got['verdict']);
        self::assertNull($got['reason']);
    }

    public function testFixWordLoneCommitOutranksEverything(): void
    {
        $got = $this->verdict([
            ['last' => self::last(), 'lone' => ['sha' => 'cc', 'time' => 1_700_000_000, 'subject' => 'Fix CSRF token check', 'fix' => true]],
            ['last' => self::last('dd', 1_700_000_500), 'lone' => null],
        ]);
        self::assertSame('recent_lone_fix', $got['verdict']);
    }

    public function testLoneWithoutFixWordIsDivergence(): void
    {
        $got = $this->verdict([
            ['last' => self::last(), 'lone' => ['sha' => 'cc', 'time' => 1_700_000_000, 'subject' => 'Rename parameter', 'fix' => false]],
            ['last' => self::last('dd'), 'lone' => null],
        ]);
        self::assertSame('recently_diverged', $got['verdict']);
    }

    public function testActivityWithoutLoneIsInSync(): void
    {
        $got = $this->verdict([
            ['last' => self::last(), 'lone' => null],
            ['last' => self::last('dd'), 'lone' => null],
        ]);
        self::assertSame('in_sync', $got['verdict']);
    }

    public function testDegradedModeStraddlingDatesStillFlagDivergence(): void
    {
        $got = $this->verdict(
            [
                ['last' => self::last('aa', self::CUTOFF + 10), 'lone' => null],
                ['last' => self::last('bb', self::CUTOFF - 10), 'lone' => null],
            ],
            logAvailable: false,
            activity: true,
        );
        self::assertSame('recently_diverged', $got['verdict']);
        self::assertSame('dates_only_divergence', $got['reason']);
    }

    public function testDegradedModeNeverFabricatesLoneFix(): void
    {
        $got = $this->verdict(
            [
                ['last' => self::last('aa', self::CUTOFF + 10), 'lone' => null],
                ['last' => self::last('bb', self::CUTOFF + 20), 'lone' => null],
            ],
            logAvailable: false,
            activity: true,
        );
        self::assertSame('in_sync', $got['verdict'], 'both members live, no lone proof — absence of evidence must stay absence, not a claim');
    }

    public function testFixPatternMatchesTheDocWordSet(): void
    {
        // The doc's set as WHOLE WORDS (roster-020 boundary edit): the
        // surviving positives are fix/fixes/fixed, security, bug/bugs/bugfix
        // — every intended crown from the old substring pattern holds.
        foreach ([
            'Fix null pointer',           // fix (the original pin)
            'SECURITY: escape output',    // security (the original pin)
            'bug hotfix',                 // the original pin: still stands via the word 'bug'
            'Fixes the security bug',     // fixes + security + bug in one subject
            'fixed the issue',            // fixed
            'bug reported upstream',      // bug
            'bugs in the parser',         // bugs
            'bugfix for rounding',        // bugfix
        ] as $subject) {
            self::assertSame(1, preg_match(ClusterHistoryAnalyzer::FIX_PATTERN, $subject), $subject);
        }
        // roster-020 negatives: the substring fabrications that used to
        // crown recent_lone_fix — no whole doc word hides inside these.
        foreach ([
            'Add debug logging',
            'rename to prefix helper',
            'suffix the constant',
            'debugging notes',
            'prefixes and suffixes',
            'hotfix rolled back',
            'bugged twice',
            'unfixed hole',
            'bugfixes shipped',
            'patch',                      // the original negative pin: still no match
        ] as $subject) {
            self::assertSame(0, preg_match(ClusterHistoryAnalyzer::FIX_PATTERN, $subject), $subject);
        }
    }

    /**
     * Drive the real consumed path for one subject: a genuinely lone
     * one-file commit through loneCommit(), so FIX_PATTERN (not a literal
     * flag) decides the fix verdict.
     *
     * The private seam rides reflection — the same idiom as
     * ClusterHistoryQuotePathTest/ClusterHistoryCutoffTest.
     *
     * @return array{sha: string, time: int, subject: string, fix: bool}|null
     */
    private function loneFor(string $subject): ?array
    {
        $analyzer = new ClusterHistoryAnalyzer(new Config(
            paths:   ['/x'],
            exclude: [],
            history: true,
        ));
        $sha = str_repeat('ab', 20);
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'loneCommit');
        /** @var array{sha: string, time: int, subject: string, fix: bool}|null $lone */
        $lone = $method->invoke(
            $analyzer,
            [['sha' => $sha, 'time' => \time() - 86_400, 'subject' => $subject, 'files' => ['a.php']]],
            'a.php',
            [],
            [$sha => true],
        );
        return $lone;
    }

    public function testDebugSubjectLoneTwinStopsCrowningTheWarning(): void
    {
        // roster-020 end-to-end: subject -> FIX_PATTERN -> fix flag ->
        // verdict. A lone "Add debug logging" commit is real divergence,
        // never the recent_lone_fix WARNING the substring hit fabricated.
        foreach (['Add debug logging', 'rename to prefix helper'] as $subject) {
            $lone = $this->loneFor($subject);
            self::assertIsArray($lone, $subject . ': the commit is genuinely lone (one-file list, no twin alias)');
            self::assertFalse($lone['fix'], $subject . ': substring hit must not crown the fix flag');
            $got = $this->verdict([
                ['last' => self::last('aa'), 'lone' => $lone],
                ['last' => self::last('bb'), 'lone' => null],
            ]);
            self::assertSame('recently_diverged', $got['verdict'], $subject);
        }
    }

    public function testFixWordSubjectOnLoneTwinStillCrownsTheWarning(): void
    {
        // Positive controls on the same real path: the intended doc words
        // still raise the flagship verdict after the boundary edit.
        foreach (['Fixes the security bug', 'bugfix', 'patched security hole'] as $subject) {
            $lone = $this->loneFor($subject);
            self::assertIsArray($lone);
            self::assertTrue($lone['fix'], $subject . ': intended whole-word match survives the boundary');
            $got = $this->verdict([
                ['last' => self::last('aa'), 'lone' => $lone],
                ['last' => self::last('bb'), 'lone' => null],
            ]);
            self::assertSame('recent_lone_fix', $got['verdict'], $subject);
        }
    }

    public function testConfigRejectsWindowBelowOneMonth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('history_window_months must be >= 1');
        new Config(paths: ['/x'], exclude: [], historyWindowMonths: 0);
    }

    public function testConfigDefaultsKeepTheUnarmedPosture(): void
    {
        $config = Config::defaults(['/x']);
        self::assertFalse($config->history);
        self::assertSame(12, $config->historyWindowMonths);
    }
}
