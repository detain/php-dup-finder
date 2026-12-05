<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Text;

use PHPUnit\Framework\TestCase;
use Phpdup\Text\LangProfiles;

/**
 * roster-S64 (fixes roster-033; OWNER ruling 2026-12-03, arm (a)): the
 * text tier's secret-material posture is full DISCLOSURE — raw-but-
 * disclosed — and this belt pins that the PROSE ships the TRUTH.
 *
 * Three arms, one per truth in the class docblock:
 *  1. the admit-roster line quoted in src/Text/TextBlockFactory.php,
 *     README.md and docs/CLI.md must equal LangProfiles::extensions()
 *     byte-for-byte in order — prose cannot rot behind the table (the
 *     :56-74-era cite in the plan row was stale-by-design; this pin is
 *     the live anchor).
 *  2. the posture sentences ('MATCHING only', 'verbatim', 'redaction')
 *     must appear in all three surfaces — no surface may quietly drop
 *     the disclosure claim.
 *  3. the claims about the DOORS must hold against the code they
 *     describe: the disk-re-read surfaces (HTML panes, JSON evidence,
 *     DiffReporter, EvidencePackBuilder, AuditMdReporter) genuinely ride
 *     SourceTextStore with no ControlText scrub there (raw bytes ship);
 *     SarifReporter and GitLabSastReporter genuinely embed no source
 *     text; no Codacy emitter exists; and the factory's own mint lines
 *     still run ControlText::substitute (the S61/S62 scrubbed doors the
 *     docblock names).
 *
 * Mutation proof (measured): appending a fake extension to
 * LangProfiles::all() in a scratch clone reddens the roster arm — ONE arm
 * per run (assertSame aborts at the first failing surface; each surface
 * is checked in the same loop, so a fix-and-rerun cycle is needed to
 * sweep all three); deleting a posture sentence, the substitute() on
 * either mint line or an AuditMd scrub venue, or bypassing SourceTextStore
 * at a named surface reddens its leg.
 */
final class TextDisclosurePostureTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../';

    /** @return array<string, string> */
    private static function surfaces(): array
    {
        return [
            'docblock' => self::ROOT . 'src/Text/TextBlockFactory.php',
            'readme' => self::ROOT . 'README.md',
            'cli' => self::ROOT . 'docs/CLI.md',
        ];
    }

    public function testAdmitRosterInProseEqualsLangProfilesExtensions(): void
    {
        $truth = LangProfiles::extensions();

        foreach (self::surfaces() as $label => $path) {
            $body = file_get_contents($path);
            self::assertIsString($body, "posture surface {$label} unreadable");
            self::assertSame(
                1,
                preg_match('/admit-roster: ([a-z ]+)$/m', $body, $m),
                "{$label} must carry the machine admit-roster line"
            );
            self::assertSame(
                $truth,
                explode(' ', $m[1]),
                "{$label} admit-roster drifted from LangProfiles::extensions()"
            );
        }
    }

    public function testPostureSentencesShipOnEverySurface(): void
    {
        foreach (self::surfaces() as $label => $path) {
            $body = file_get_contents($path);
            self::assertIsString($body);
            foreach (['MATCHING only', 'verbatim', 'redaction', 'NUL/LF/CR/ESC'] as $token) {
                self::assertStringContainsString(
                    $token,
                    $body,
                    "{$label} dropped the '{$token}' posture claim"
                );
            }
        }
    }

    public function testDiskReReadDoorsPublishRawBytesAsTheProseClaims(): void
    {
        /* Shared store: the disk reader behind every raw surface, itself
         * unscrubbed — the docblock's 'ORIGINAL bytes' claim lives here. */
        $store = file_get_contents(self::ROOT . 'src/Reporting/SourceTextStore.php');
        self::assertIsString($store);
        self::assertStringNotContainsString(
            'ControlText::substitute',
            $store,
            'SourceTextStore now scrubs — the raw-bytes posture prose is a lie'
        );

        /* Every surface the docblock names re-reads through that store... */
        foreach (['HtmlReporter', 'JsonReporter', 'DiffReporter', 'EvidencePackBuilder', 'AuditMdReporter'] as $class) {
            $body = file_get_contents(self::ROOT . "src/Reporting/{$class}.php");
            self::assertIsString($body, "{$class} moved — re-anchor the docblock");
            self::assertStringContainsString(
                'SourceTextStore',
                $body,
                "{$class} no longer rides the shared disk reader the docblock names"
            );
        }

        /* ...and the HTML/JSON/Diff/evidence-pack bytes leave unscrubbed
         * (their ControlText use is path refusal, not source scrub). */
        foreach (['HtmlReporter', 'JsonReporter', 'DiffReporter', 'EvidencePackBuilder'] as $class) {
            $body = file_get_contents(self::ROOT . "src/Reporting/{$class}.php");
            self::assertStringNotContainsString(
                'ControlText::substitute',
                $body,
                "{$class} now scrubs source bytes — the 'ORIGINAL bytes' prose is a lie"
            );
        }

        /* AuditMd's own inline/code venues ARE docblock-named scrubbed
         * doors (control bytes only, secrets intact) — pin they ship. */
        $audit = file_get_contents(self::ROOT . 'src/Reporting/AuditMdReporter.php');
        self::assertGreaterThanOrEqual(
            2,
            substr_count((string) $audit, 'ControlText::substitute'),
            'AuditMd inline/code scrub venues named by the docblock are gone'
        );
    }

    public function testIdentityOnlyPublishersStillCarryNoSourceText(): void
    {
        foreach (['SarifReporter', 'GitLabSastReporter'] as $class) {
            $body = file_get_contents(self::ROOT . "src/Reporting/{$class}.php");
            self::assertIsString($body);
            self::assertStringNotContainsString(
                'SourceTextStore',
                $body,
                "{$class} now embeds source text — the docblock's no-member-bytes claim must be re-derived"
            );
        }

        self::assertFileDoesNotExist(
            self::ROOT . 'src/Reporting/CodacyReporter.php',
            'a Codacy emitter now ships — the docblock line claiming none exists is stale'
        );
    }

    public function testMintDoorsStillSubstituteTheForgeBytesClass(): void
    {
        $body = file_get_contents(self::ROOT . 'src/Text/TextBlockFactory.php');
        self::assertIsString($body);
        self::assertGreaterThanOrEqual(
            2,
            substr_count($body, 'ControlText::substitute'),
            'the S61 fold-stream and S62 name mint doors are the FORGE_BYTES (NUL/LF/CR/ESC) '
                . 'substitute sinks the docblock names — wider control claims belong to the tokenizer gate, not these doors'
        );
    }
}
