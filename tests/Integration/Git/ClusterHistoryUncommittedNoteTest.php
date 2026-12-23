<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\ClusterHistoryAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * roster-S43 (fixes roster-026) — the notes() census gains the
 * uncommitted_member bucket the classifier actually emits.
 *
 * BEFORE (the finding): a member whose blame line carries the zero sha
 * (working-tree edits, no committed touch) parses through BlameIndex as
 * last=null, classify() answers unmeasurable with reason
 * 'uncommitted_member'... and notes() dropped it silently: the reason
 * was never in the $counts enumeration, so the isset() screen discarded
 * the increment and no note line was ever minted. The bucket existed in
 * the facts and vanished from the note — the "skip-with-one-aggregated-
 * note" promise broke for its most common trigger (dirty worktrees).
 *
 * AFTER: the bucket is first-class in the enumeration, the isset() no
 * longer drops it, and the note line is worded after the untracked_files
 * sibling — same voice, single-voiced note grammar, no third aggregation
 * phrasing.
 *
 * The driving leg runs the REAL classify() over a zero-sha fact (last=
 * null is exactly what a ZERO_SHA blame line becomes after BlameIndex
 * parsing) and feeds its verdict through the established clusterFacts
 * reflection seam (the ClusterHistoryTimeoutNoteTest precedent): notes()
 * only reads verdict/reason, and manufacturing a live dirty worktree to
 * re-test the blame leg here would test the transport, not the census.
 */
final class ClusterHistoryUncommittedNoteTest extends TestCase
{
    private function analyzer(): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(
            paths:   ['/x'],
            exclude: [],
            history: true,
        ));
    }

    /** @param list<array{verdict: string, reason: string|null}> $verdicts */
    private function seedFacts(ClusterHistoryAnalyzer $analyzer, array $verdicts): void
    {
        $ref = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'clusterFacts');
        $all = [];
        foreach ($verdicts as $i => $verdict) {
            $all['c' . $i] = $verdict;
        }
        $ref->setValue($analyzer, $all);
    }

    /**
     * The reason path itself: a member with last=null (the ZERO_SHA
     * line's parsed shape) classifies unmeasurable/uncommitted_member —
     * the token the census now counts.
     */
    public function testZeroShaFactClassifiesAsUncommittedMember(): void
    {
        $classified = ClusterHistoryAnalyzer::classify([
            'members' => [
                ['file' => 'a.php', 'last' => null, 'lone' => null, 'author' => null],
                ['file' => 'b.php', 'last' => ['sha' => 'dead000000000000000000000000000000000000', 'time' => 100, 'msg' => 'x'], 'lone' => null, 'author' => null],
            ],
            'activity' => true,
        ], true, [null, 100], 200);

        self::assertSame(ClusterHistoryAnalyzer::VERDICT_UNMEASURABLE, $classified['verdict']);
        self::assertSame('uncommitted_member', $classified['reason'], 'zero-sha (never-committed) members answer with the bucket the census must count');
    }

    public function testNoteShowsTheBucketCountedThroughRealClassify(): void
    {
        $classified = ClusterHistoryAnalyzer::classify([
            'members' => [
                ['file' => 'a.php', 'last' => null, 'lone' => null, 'author' => null],
            ],
            'activity' => true,
        ], true, [null], 200);

        $analyzer = $this->analyzer();
        $this->seedFacts($analyzer, [$classified, $classified]);

        $notes = $analyzer->notes();

        self::assertContains(
            sprintf('history: %d clusters have members with uncommitted changes — those clusters report unmeasurable', 2),
            $notes,
            'roster-026 AFTER: the bucket is present AND counted (BEFORE: it existed in the facts and vanished from the note)'
        );
    }

    public function testNoteIsWordedAfterTheUntrackedFilesSibling(): void
    {
        $analyzer = $this->analyzer();
        $this->seedFacts($analyzer, [
            ['verdict' => ClusterHistoryAnalyzer::VERDICT_UNMEASURABLE, 'reason' => 'uncommitted_member'],
            ['verdict' => ClusterHistoryAnalyzer::VERDICT_UNMEASURABLE, 'reason' => 'untracked_files'],
        ]);

        $notes = $analyzer->notes();
        $untracked = sprintf('history: %d clusters have untracked members — those clusters report unmeasurable', 1);
        $uncommitted = sprintf('history: %d clusters have members with uncommitted changes — those clusters report unmeasurable', 1);

        self::assertContains($untracked, $notes, 'the sibling voice is untouched');
        self::assertContains($uncommitted, $notes, 'same voice: history: N clusters have X — those clusters report unmeasurable');
        self::assertGreaterThan(
            array_search($untracked, $notes, true),
            array_search($uncommitted, $notes, true),
            'the note is emitted next to its untracked_files sibling, not as a third aggregation phrasing'
        );
    }

    public function testNoUncommittedNoteWithoutUncommittedVerdicts(): void
    {
        $analyzer = $this->analyzer();
        $this->seedFacts($analyzer, [
            ['verdict' => ClusterHistoryAnalyzer::VERDICT_UNMEASURABLE, 'reason' => 'git_timeout'],
        ]);

        $joined = implode("\n", $analyzer->notes());
        self::assertStringNotContainsString('uncommitted changes', $joined, 'the note is minted only by counted uncommitted_member verdicts');
    }
}
