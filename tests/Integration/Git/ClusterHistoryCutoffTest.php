<?php
declare(strict_types=1);

namespace Phpdup\Tests\Integration\Git;

use Phpdup\Cli\Config;
use Phpdup\Git\ClusterHistoryAnalyzer;
use Phpdup\Git\HistoryCache;
use PHPUnit\Framework\TestCase;

/**
 * roster-S28 (fixes roster-025 + roster-028) — history window cutoff:
 * UTC-pinned snap and false-proof guard.
 *
 * Two defects shared the exact lines the historic constructor used:
 *
 *  1. (roster-025, the GC-04 doc/code mismatch) strtotime('midnight', …)
 *     resolves 'midnight' through the HOST timezone, so the cutoff — and
 *     with it the `--since` argument and the logKey cache key — shifted by
 *     the host's UTC offset while the display side (formatDate's gmdate)
 *     always spoke UTC. docs/config-schema.json ("snapped to a UTC day
 *     boundary … stable for the calendar day") promised what the code did
 *     not do. The cure is a DateTimeImmutable anchored with an explicit
 *     UTC zone, snapped to UTC midnight: cutoff and display now share one
 *     epoch semantics (the two doc lines stand untouched — the code
 *     becomes true to the promise).
 *
 *  2. (roster-028, the SEC-04 silent-wide window) 'midnight' over an
 *     out-of-range anchor answers false, and (int)false lands the cutoff
 *     on epoch 0: `--since=@0`, logKey '<head8>-0', every commit in the
 *     window — silent full history dressed as a 12-month read. timelib
 *     does not even refuse absurd month counts: it WRAPS, to ±83-million-
 *     year dates either direction (probe at tip: '-999999999 months' ->
 *     -2.6e15, '-PHP_INT_MAX months' -> +2.2e15). windowMonths arrives
 *     >= 1 by construction (ConfigLoader::NUMERIC_KEYS floor, Config's
 *     own >= 1 refusal, the analyzer's max(1, …) belt) but has NO
 *     ceiling, so the guard is load-bearing: any cutoff outside [1, now)
 *     is refused to 1 — an absurd window honestly means "everything
 *     since epoch", never the 0 sentinel, never a silently future one.
 *
 * The private seam is driven through reflection on purpose — the same
 * idiom as ClusterHistoryRelOfTest (the class doc there names this S28
 * link of the chain): widening resolveCutoffTime for a test would grow
 * the surface S29/S30 build behind, for zero product need.
 */
final class ClusterHistoryCutoffTest extends TestCase
{
    // A fixed instant mid-UTC-day: 2025-12-06T05:46:40Z. Anchoring every
    // expectation on a fixed $now keeps the pins deterministic (host clock
    // irrelevant) — and mid-day is deliberate: any non-zero host offset
    // moves what a host-tz 'midnight' would have answered, so the UTC
    // pins below are hostile to the pre-fix shape, not accidentally equal.
    private const NOW = 1765000000;

    // 2024-12-06T00:00:00Z — UTC midnight exactly 12 months before NOW.
    private const CUTOFF_12M = 1733443200;

    // Every window that defeats the calendar one way or another: deep
    // pre-epoch negatives, both timelib wrap directions, and the absurd
    // ceilings a ceiling-less config key admits.
    private const HOSTILE_WINDOWS = [672, 1200, 8333333, 999999999, 1000000000000, PHP_INT_MAX];

    private static function cutoff(int $months, int $now = self::NOW): int
    {
        $method = new \ReflectionMethod(ClusterHistoryAnalyzer::class, 'resolveCutoffTime');
        return $method->invoke(null, $months, $now);
    }

    // ------------------------------------------------------------------ UTC snap

    public function testCutoffSnapsToUtcMidnightNotHostLocaltime(): void
    {
        self::assertSame(self::CUTOFF_12M, self::cutoff(12), '12 months off the fixed anchor lands on the exact UTC-midnight epoch');
        self::assertSame('00:00:00', \gmdate('H:i:s', self::cutoff(12)), 'the snap is ON the UTC day boundary');
        self::assertSame('2024-12-06', \gmdate('Y-m-d', self::cutoff(12)), 'and the boundary is the window-open day in UTC');
    }

    public function testCutoffAndGmdateDisplayAgreeOnOneEpochSemantics(): void
    {
        // The display side (formatDate) is gmdate('Y-m-d', …) — UTC. The
        // cutoff day rendered through that very display must equal the
        // window-open day computed independently in UTC: one semantics,
        // no day apart. (Pre-fix this held only on UTC hosts.)
        foreach ([1, 6, 12, 42, 120] as $months) {
            $day = (new \DateTimeImmutable('@' . self::NOW, new \DateTimeZone('UTC')))
                ->modify('-' . $months . ' months')
                ->format('Y-m-d');
            self::assertSame($day, \gmdate('Y-m-d', self::cutoff($months)), $months . ' months: cutoff day == displayed day');
        }
    }

    public function testHostTimezoneCannotMoveTheCutoff(): void
    {
        // S09-era idiom (TimeseriesReporterTest): save, set, finally
        // restore. The offsets span ±14h, half-hour, and a date-line flip.
        // 2026-12-14 (CI-repair lane): Pacific/Honolulu, not the legacy
        // 'US/Hawaii' backward alias — the CI runner's tzdata carries the
        // region/city zones but not the backward links, and the invalid-ID
        // notice trips failOnNotice on all three legs. Same -10:00 offset,
        // canonical Zone tab name, every version ships it.
        $offsets = ['Asia/Tokyo', 'Pacific/Honolulu', 'Pacific/Kiritimati', 'Australia/Lord_Howe'];
        $previous = \date_default_timezone_get();
        try {
            foreach ($offsets as $tz) {
                \date_default_timezone_set($tz);

                self::assertSame(
                    self::CUTOFF_12M,
                    self::cutoff(12),
                    $tz . ': the UTC-pinned cutoff is immune to the host timezone',
                );

                // Anti-vacuity for this very pin: the PRE-FIX expression,
                // same fixed anchor, visibly disagrees at every one of
                // these offsets — this is exactly the shift the pin kills.
                $preFix = (int) \strtotime('midnight', \strtotime('-12 months', self::NOW));
                self::assertNotSame(
                    self::CUTOFF_12M,
                    $preFix,
                    $tz . ': the historic host-tz expression must be observably shifted here, or the pin above is vacuous',
                );
            }
            // Control: on a UTC host the old expression agreed — the
            // defect was host-relative, not universally broken.
            \date_default_timezone_set('UTC');
            self::assertSame(self::CUTOFF_12M, (int) \strtotime('midnight', \strtotime('-12 months', self::NOW)));
        } finally {
            \date_default_timezone_set($previous);
        }
    }

    // ------------------------------------------------------------------ false-proof guard

    public function testAbsurdWindowsAreRefusedToTheEpochFloorNeverTheZeroSentinel(): void
    {
        foreach (self::HOSTILE_WINDOWS as $months) {
            $cutoff = self::cutoff($months);
            self::assertGreaterThanOrEqual(1, $cutoff, $months . ': cutoffTime must never be 0 (the --since=@0 / <head8>-0 sentinel)');
            self::assertLessThan(self::NOW, $cutoff, $months . ': a wrapped-future cutoff is the silent-inverted window — same defect, opposite sign');
        }
        // The clamp itself pinned at both wrap directions (probe facts in
        // the class doc): negative wrap and future wrap both answer 1.
        self::assertSame(1, self::cutoff(999999999), '-83-million-year wrap -> honest full history via 1');
        self::assertSame(1, self::cutoff(PHP_INT_MAX), '+71-million-year wrap -> honest full history via 1');
        // A genuinely deep-but-positive pre-2000 window survives the guard
        // unclamped: 660 months off 2025-12-06 is 1970-12-06, epoch 29289600.
        self::assertSame(29289600, self::cutoff(660), 'the guard clamps wraps, not legitimate long windows');
        self::assertSame(1, self::cutoff(672), 'the pre-epoch side (1969-12-06) is the clamp boundary past 660');
    }

    public function testLogKeyAndSinceArgumentNeverCarryTheZeroShape(): void
    {
        // The consumer legs: logKey(head, cutoff) built '<head8>-0' and
        // git ran '--since=@0' whenever the parse collapsed. The 0-disabled
        // cache answers keys without touching disk.
        $cache = new HistoryCache('');
        $head  = \str_repeat('a', 40);
        foreach ([1, 12, 660, ...self::HOSTILE_WINDOWS] as $months) {
            $cutoff = self::cutoff($months);
            $key    = $cache->logKey($head, $cutoff);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[1-9][0-9]*$/', $key, $months . ': logKey is head8-positivetime, never head8-0');
            self::assertNotSame('--since=@0', '--since=@' . $cutoff, $months . ': the git leg must never see --since=@0');
        }
    }

    // ------------------------------------------------------------------ full chain (real clock, real Config)

    public function testConstructorCutoffStaysInTheIntervalForEveryConfigWindow(): void
    {
        $prop = new \ReflectionProperty(ClusterHistoryAnalyzer::class, 'cutoffTime');
        foreach ([1, 12, 1200, PHP_INT_MAX] as $months) {
            $analyzer = new ClusterHistoryAnalyzer(new Config(
                paths:                ['/x'],
                exclude:              [],
                history:              true,
                historyWindowMonths:  $months,
            ));
            $cutoff = $prop->getValue($analyzer);
            self::assertIsInt($cutoff);
            self::assertGreaterThanOrEqual(1, $cutoff, $months . ': constructed cutoffTime is never 0');
            self::assertLessThanOrEqual(\time(), $cutoff, $months . ': constructed cutoffTime is never in the future');
        }
    }

    public function testNegativeWindowIsDeadAtTheConfigBoundary(): void
    {
        // Trace for the guard matrix: windowMonths cannot reach the
        // analyzer negative — ConfigLoader::NUMERIC_KEYS carries floor 1
        // (no ceiling) and Config re-refuses at construction, which is why
        // the hostile domain HERE is huge-positive only.
        $this->expectException(\InvalidArgumentException::class);
        new Config(paths: ['/x'], exclude: [], history: true, historyWindowMonths: -5);
    }
}
