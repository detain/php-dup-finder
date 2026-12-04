<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\InitCommand;
use Phpdup\Cli\ProjectProfileDetector;
use PHPUnit\Framework\TestCase;

/**
 * once-S25 (php-dup-finder-once-048): the profile rosters render from ONE
 * source — ProjectProfileDetector::KNOWN_PROFILES.
 *
 * The finding: `init --profile`'s hand-typed shorthand
 * `(laravel|symfony|drupal|wordpress|generic|db-aware-*)` omitted myadmin
 * (a profile the detector answers for and ships a pack behind) and collapsed
 * the 29 db-aware packs behind a wildcard; the docs/CLI.md init cell and the
 * AGENTS/CLAUDE roster lines carried the same stale prose. The existing
 * once-S16 belt (ProjectProfileDetectorTest::testProfileSurfacesAgreeWithDisk)
 * already ties disk, KNOWN_PROFILES, the analyze --profile help cell and its
 * docs row; this belt closes the remaining surfaces — each one RENDERED from
 * the live roster and grepped back, so a drift fails loud:
 *
 * 1. InitCommand's --profile description IS the rendered live roster
 *    (full names, myadmin present — no shorthand to rot).
 * 2. docs/CLI.md's init cell carries the same 35-name list (table-escaped).
 * 3. AGENTS.md and CLAUDE.md (Caliber twins): expanding the framework +
 *    db-aware brace rosters yields exactly KNOWN_PROFILES — in BOTH files.
 */
final class ProfileRosterBeltTest extends TestCase
{
    /** @return list<string> */
    private static function roster(): array
    {
        return ProjectProfileDetector::knownProfiles();
    }

    public function testInitCommandAdvertisesTheLiveRosterInFull(): void
    {
        $expected = 'Manually specify a profile (' . implode('|', self::roster()) . ')';
        $description = (new InitCommand())->getDefinition()->getOption('profile')->getDescription();

        $this->assertSame(
            $expected,
            $description,
            'the init --profile roster must BE the rendered KNOWN_PROFILES (one source)',
        );
        $this->assertStringContainsString('myadmin', $description, 'the shorthand must stop omitting myadmin');
    }

    public function testCliDocsInitCellCarriesTheSameList(): void
    {
        $docs = file_get_contents(dirname(__DIR__, 3) . '/docs/CLI.md');
        $this->assertIsString($docs);

        // Markdown tables escape pipes even inside the cell prose; the cell
        // must carry the identical roster, table-escaped.
        $needle = '(' . implode('\|', self::roster()) . ')';
        $this->assertStringContainsString(
            $needle,
            $docs,
            'docs/CLI.md init cell no longer renders the KNOWN_PROFILES roster',
        );
    }

    public function testAgentsAndClaudeRosterLinesEqualTheLiveRoster(): void
    {
        $known = self::roster();

        foreach (['AGENTS.md', 'CLAUDE.md'] as $file) {
            $md = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
            $this->assertIsString($md);

            $names = $this->expandRosterLines($md, $file);
            $this->assertContains('myadmin', $names, "$file: the framework roster must name myadmin (once-048)");

            $expected = $known;
            sort($expected);
            $this->assertSame(
                $expected,
                $names,
                "$file: the framework + db-aware roster lines together must equal KNOWN_PROFILES",
            );
        }
    }

    /**
     * Expands the two brace rosters ("Framework profiles:" +
     * "DB-aware symbol packs:") into a sorted, de-prefixed name list.
     *
     * @return list<string>
     */
    private function expandRosterLines(string $md, string $file): array
    {
        if (preg_match('/^- Framework profiles: `profiles\/\{([^}]*)\}\.json`/m', $md, $fm) !== 1) {
            $this->fail("$file: no parseable 'Framework profiles:' roster line");
        }
        if (preg_match('/^- DB-aware symbol packs: `profiles\/db-aware-\{([^}]*)\}\.json`/m', $md, $dm) !== 1) {
            $this->fail("$file: no parseable 'DB-aware symbol packs:' roster line");
        }

        $names = array_map(
            static fn (string $name): string => trim($name),
            explode(',', $fm[1]),
        );
        foreach (explode(',', $dm[1]) as $name) {
            $names[] = 'db-aware-' . trim($name);
        }
        $names = array_values(array_unique($names));
        sort($names);
        return $names;
    }
}
