<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use PHPUnit\Framework\TestCase;
use Phpdup\Git\ClusterHistory;

/**
 * once-S190 — the ownership sidecar is the fifth trailing param of the
 * value object, defaulted so every pre-step construction (the analyzer,
 * the reporter-history tests, the evidence-pack builder) keeps compiling
 * UNTOUCHED. The belt pins both directions: legacy arity still works and
 * answers empty, and an armed construction round-trips the map verbatim.
 */
final class ClusterHistoryOwnershipTest extends TestCase
{
    public function testLegacyFourArgConstructionStillCompilesAndAnswersEmpty(): void
    {
        $history = new ClusterHistory(
            rows:         [['cluster' => 'C-1', 'verdict' => 'recent_lone_fix', 'reason' => null, 'members' => [], 'co_change' => []]],
            windowMonths: 12,
            omitted:      0,
            notes:        [],
        );

        self::assertSame([], $history->ownership, 'unarmed-era shape: no ownership map means no ownership surface');
    }

    public function testOwnershipMapRoundTripsVerbatim(): void
    {
        $ownership = [
            'C-1' => [
                ['file' => 'a.php', 'author' => 'Ann <ann@example.com>', 'date' => '2026-01-02'],
                ['file' => 'b.php', 'author' => null, 'date' => null],
            ],
        ];

        $history = new ClusterHistory(rows: [], windowMonths: 6, omitted: 0, notes: [], ownership: $ownership);

        self::assertSame($ownership, $history->ownership);
        self::assertArrayNotHasKey('C-nope', $history->ownership, 'unknown ids answer absent');
    }
}
