<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\GitCli;
use PHPUnit\Framework\TestCase;

/**
 * roster-S42 (fixes roster-051) — the git_timeout note interpolates
 * GitCli::TIMEOUT_SECONDS; the "(15s)" literal retires from src.
 *
 * Agreement law, two arms:
 *  - the full-note arm rebuilds the expected text from the SAME const via
 *    the same number_format render, so a const change auto-tracks here —
 *    and an src that drifted back to an independent literal reddens this
 *    arm the moment the const moves.
 *  - the value floor pins the current const's rendered bytes ("15"), so a
 *    const change also reddens loudly and forces a deliberate review of
 *    every consumer surface (the shipped bytes today stay "15s").
 *
 * clusterFacts is written through reflection on purpose (the established
 * ClusterHistoryAnnotateTest seam): notes() only reads verdict/reason,
 * and driving the real git sidecar to manufacture a deadline verdict
 * would re-test the transport, not the grammar.
 */
final class ClusterHistoryTimeoutNoteTest extends TestCase
{
    private function analyzer(): ClusterHistoryAnalyzer
    {
        return new ClusterHistoryAnalyzer(new Config(
            paths:   ['/x'],
            exclude: [],
            history: true,
        ));
    }

    /** @param list<string> $reasons */
    private function seedUnmeasurable(ClusterHistoryAnalyzer $analyzer, array $reasons): void
    {
        $ref = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'clusterFacts');
        $all = [];
        foreach ($reasons as $i => $reason) {
            $all['c' . $i] = ['verdict' => ClusterHistoryAnalyzer::VERDICT_UNMEASURABLE, 'reason' => $reason];
        }
        $ref->setValue($analyzer, $all);
    }

    public function testTimeoutNoteAgreesWithTheDeadlineConst(): void
    {
        $analyzer = $this->analyzer();
        $this->seedUnmeasurable($analyzer, ['git_timeout', 'git_timeout', 'untracked_files']);

        $notes = $analyzer->notes();
        $joined = implode("\n", $notes);

        self::assertStringContainsString(
            sprintf('history: %d clusters hit a git deadline (%ss) — those clusters report unmeasurable', 2, number_format(GitCli::TIMEOUT_SECONDS)),
            $joined,
            'the deadline note is rebuilt from GitCli::TIMEOUT_SECONDS — note text and const agree by construction'
        );
        self::assertStringNotContainsString(
            'hit a git deadline (0s)',
            $joined,
            'the interpolated slot is never rendered empty or zero'
        );
    }

    public function testRenderedDeadlineBytesAreStableToday(): void
    {
        self::assertSame(
            '15',
            number_format(GitCli::TIMEOUT_SECONDS),
            'the const renders "15" so the shipped note keeps the byte-identical "(15s)" — a const change reddens this floor on purpose'
        );

        $analyzer = $this->analyzer();
        $this->seedUnmeasurable($analyzer, ['git_timeout']);
        self::assertStringContainsString('(15s)', $analyzer->notes()[0] ?? '', 'interpolation changes the source, never the bytes');
    }

    public function testNoDeadlineNoteWithoutTimeoutVerdicts(): void
    {
        $analyzer = $this->analyzer();
        $this->seedUnmeasurable($analyzer, ['untracked_files', 'history_unparseable']);

        $joined = implode("\n", $analyzer->notes());
        self::assertStringNotContainsString('git deadline', $joined, 'the note is minted only by counted git_timeout verdicts');
    }
}
