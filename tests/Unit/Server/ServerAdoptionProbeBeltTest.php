<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Server;

use PHPUnit\Framework\TestCase;

/**
 * C.17 belt (resid pass 2026-12-02) — the serve-side process layer must
 * stay PASSIVE toward the adoption-probe seam.
 *
 * PlacementAdvisor::armAdoptionProbe() is a documented stale-static seam:
 * its only production writer is ReportStage::run(), which re-arms on EVERY
 * pipeline run — unarmed runs pass null, restoring the byte-frozen
 * conservative payloads — so even the long-lived `serve` workers cannot
 * carry a ledger across runs. The server layer must therefore never arm
 * it itself: an arming call (or a locally-constructed helperAdoption row
 * source) inside Application/AnalysisWorker would put `serve` in control
 * of the depth switch and reopen the cross-run leak the design closed.
 *
 * Static source belt (8.2 pairing-belt precedent, ToolServerTest style):
 * greps the real file bodies, so a future refactor that wires the probe
 * through the server layer fails red here instead of silently opting the
 * server into adoption depth. Pinned stronger than "never with non-null":
 * the token itself must not appear at all — the seam has one writer.
 */
final class ServerAdoptionProbeBeltTest extends TestCase
{
    /** @return array<string, string> class label => file body */
    private static function serverBodies(): array
    {
        $bodies = [];
        foreach (
            [
                'Application'      => '/src/Server/Application.php',
                'AnalysisWorker'   => '/src/Server/AnalysisWorker.php',
            ] as $label => $relative
        ) {
            $body = @file_get_contents(dirname(__DIR__, 3) . $relative);
            self::assertIsString($body, "belt must find {$relative}");
            self::assertStringContainsString(
                "class {$label}",
                $body,
                "belt must be bound to the real {$label} body",
            );
            $bodies[$label] = $body;
        }
        return $bodies;
    }

    public function testServerLayerNeverArmsTheAdoptionProbe(): void
    {
        foreach (self::serverBodies() as $label => $body) {
            self::assertStringNotContainsString(
                'armAdoptionProbe',
                $body,
                "{$label} must never call PlacementAdvisor::armAdoptionProbe — ReportStage is the seam's only writer",
            );
            self::assertStringNotContainsString(
                'helperAdoption',
                $body,
                "{$label} must not reach the adoption row source (indirect arming path)",
            );
            self::assertStringNotContainsString(
                'PlacementAdvisor',
                $body,
                "{$label} must not reference PlacementAdvisor at all",
            );
        }
    }
}
