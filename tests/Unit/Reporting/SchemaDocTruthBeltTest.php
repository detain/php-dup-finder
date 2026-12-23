<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Reporting;

use PHPUnit\Framework\TestCase;
use Phpdup\Reporting\JsonSchemaSpec;
use ReflectionMethod;
use RuntimeException;

/**
 * E-56 (once-001): the schema-contract docs truth belt.
 *
 * The contract docs advertise a CURRENT schema version and a CURRENT key
 * roster; `JsonSchemaSpec` ships the truth. Every stale claim class the
 * review found (docs pinned at 1.8-era, the summary roster short of the
 * 1.9/1.10 trailing keys, the ML doc's "schema 1.6" id anchor) is exactly
 * what this belt exists to make impossible going forward: it PARSES the
 * doc files and compares the documented figures against the class read at
 * runtime. A future SCHEMA_VERSION bump or summaryShape()/topLevelShape()
 * shape change therefore FAILS this belt until the docs are refreshed —
 * the self-correcting posture the plan asked to mint (mutation-proven at
 * implementation: bumping the constant in a scratch copy reddens the
 * version anchors).
 *
 * Historical prose is deliberately NOT policed here: changelog sections,
 * "Since 1.8 (trailing)" provenance columns, dated revision stamps and
 * the MINOR-bump policy example are true as history and must survive any
 * future bump. Only machine-readable CURRENT-truth anchors are pinned:
 *
 *   docs/JETBRAINS_PLUGIN.md
 *     - "## JSON shape (schema X.Y)"                     -> SCHEMA_VERSION
 *     - "currently `\"X.Y\"`"                             -> SCHEMA_VERSION
 *     - "### `summary` — N unconditional keys" + table   -> summaryShape()
 *     - the conditional-key table                        -> declared arms
 *     - "takes <word> demand-armed flags"                -> arm count
 *     - the top-level keys table                         -> topLevelShape()
 *   docs/CLI.md
 *     - "`summary` object (schema X.Y; ...)"             -> SCHEMA_VERSION
 *   docs/config-schema.json (fix round 1, r1 Finding 1)
 *     - BAN on any "schema X.Y" figure: the file is a pure
 *       current-surface document, so a version figure there is a stale
 *       claim the moment it is written — the sweep made it versionless
 *       and this leg keeps it that way under every future bump
 *
 * docs/ML.md carries no current-version anchor (its former "at JSON
 * schema 1.6" id claim was re-spelled as the schema-invariance truth at
 * this step); its future claims should join the anchor roster here.
 */
final class SchemaDocTruthBeltTest extends TestCase
{
    private const JETBRAINS_DOC = 'docs/JETBRAINS_PLUGIN.md';
    private const CLI_DOC = 'docs/CLI.md';
    private const CONFIG_SCHEMA_DOC = 'docs/config-schema.json';

    public function testJetbrainsSectionHeaderAdvertisesTheRuntimeSchemaVersion(): void
    {
        $doc = self::readDoc(self::JETBRAINS_DOC);

        $matched = preg_match('/## JSON shape \(schema (\d+\.\d+)\)/', $doc, $header);
        self::assertTrue($matched === 1, 'JETBRAINS_PLUGIN.md lost its "## JSON shape (schema X.Y)" anchor');
        self::assertSame(
            JsonSchemaSpec::SCHEMA_VERSION,
            $header[1],
            'the JSON shape section header advertises a stale schema version'
        );
    }

    public function testJetbrainsConsumerProseAdvertisesTheRuntimeSchemaVersion(): void
    {
        $doc = self::readDoc(self::JETBRAINS_DOC);

        $matched = preg_match('/currently `"(\d+\.\d+)"`/', $doc, $prose);
        self::assertTrue($matched === 1, 'JETBRAINS_PLUGIN.md lost its "currently `\"X.Y\"`" anchor');
        self::assertSame(
            JsonSchemaSpec::SCHEMA_VERSION,
            $prose[1],
            'the consumer prose advertises a stale SCHEMA_VERSION — refresh it with every bump'
        );
    }

    public function testCliSummaryObjectClaimAdvertisesTheRuntimeSchemaVersion(): void
    {
        $doc = self::readDoc(self::CLI_DOC);

        $matched = preg_match('/`summary` object \(schema (\d+\.\d+); `JsonSchemaSpec::summaryShape\(\)`\)/', $doc, $claim);
        self::assertTrue($matched === 1, 'CLI.md lost its "`summary` object (schema X.Y; ...)" anchor');
        self::assertSame(
            JsonSchemaSpec::SCHEMA_VERSION,
            $claim[1],
            'the CLI bucketing claim advertises a stale schema version'
        );
    }

    public function testJetbrainsSummaryTableRosterMatchesUnarmedSummaryShape(): void
    {
        $doc = self::readDoc(self::JETBRAINS_DOC);
        $documented = self::tableFirstColumn($doc, '### `summary` — ', 'Accounting law while all buckets are tracked');
        $live = array_keys(JsonSchemaSpec::summaryShape());

        $matched = preg_match('/### `summary` — (\d+) unconditional keys/', $doc, $countClaim);
        self::assertTrue($matched === 1, 'JETBRAINS_PLUGIN.md lost its "N unconditional keys" anchor');
        self::assertCount(
            (int) $countClaim[1],
            $live,
            'the documented unconditional-key COUNT no longer matches summaryShape()'
        );
        self::assertSame(
            $live,
            $documented,
            'the documented summary key ROSTER no longer matches summaryShape() in emission order'
        );
    }

    public function testJetbrainsConditionalTableRosterMatchesDeclaredDemandArms(): void
    {
        $doc = self::readDoc(self::JETBRAINS_DOC);
        $documented = self::tableFirstColumn($doc, '| Conditional key | Arm |', 'When several arms are on');

        $base = array_keys(JsonSchemaSpec::summaryShape());
        $armed = array_keys(JsonSchemaSpec::summaryShape(
            armed: true,
            historyArmed: true,
            vendoredArmed: true,
            callsArmed: true,
            literalsArmed: true,
            rollups: true,
            themes: true,
            scopeLabels: true,
        ));
        $conditional = array_slice($armed, count($base));

        self::assertSame(
            $conditional,
            $documented,
            'the documented conditional-key roster no longer matches the demand-armed arms of summaryShape()'
        );
    }

    public function testJetbrainsDemandArmedFlagCountMatchesSummaryShapeArms(): void
    {
        $doc = self::readDoc(self::JETBRAINS_DOC);

        $matched = preg_match('/takes\s+(\w+)\s+demand-armed/', $doc, $prose);
        self::assertTrue($matched === 1, 'JETBRAINS_PLUGIN.md lost its "takes <N> demand-armed flags" anchor');
        $documented = self::numberWord($prose[1]);

        $armCount = count((new ReflectionMethod(JsonSchemaSpec::class, 'summaryShape'))->getParameters());
        self::assertSame(
            $armCount,
            $documented,
            'the prose arm count no longer matches summaryShape()\'s parameter roster'
        );
    }

    public function testJetbrainsTopLevelTableRosterMatchesTopLevelShape(): void
    {
        $doc = self::readDoc(self::JETBRAINS_DOC);
        $documented = self::tableFirstColumn($doc, '### Top-level keys', '### `summary` — ');

        self::assertSame(
            array_keys(JsonSchemaSpec::topLevelShape()),
            $documented,
            'the documented top-level key roster no longer matches topLevelShape() in emission order'
        );
    }

    /**
     * E-56 fix round 1 (review r1 Finding 1): docs/config-schema.json is a
     * pure CURRENT-surface document — it mirrors live property semantics,
     * so it has no business naming any schema figure at all. A
     * "rides schema 1.8"-style clause there is a present-tense claim that
     * goes false on every future bump; the five such clauses were swept
     * to the versionless posture ("ride(s) the current schema — NO
     * SCHEMA_VERSION change"), mirroring the CLI.md sweep. This leg keeps
     * it that way: ANY "schema X.Y" figure reintroduced into the file
     * (or surviving a bulk rewrite) reddens the belt. Unlike the JETBRAINS
     * version anchors this is a BAN, not a figure-compare — a ban holds
     * under every future bump and therefore also closes the r1 finding's
     * second limb ("unpolicied going forward"). Carve-out law stays named
     * in the descriptions (idiom_census/vendored_duplicates/corpus_rollups);
     * only the stale version figure is policed out.
     */
    public function testConfigSchemaCarriesNoSchemaVersionFigures(): void
    {
        $doc = self::readDoc(self::CONFIG_SCHEMA_DOC);

        $hits = preg_match_all('/[Ss]chema\s+(?:version\s+)?1\.\d+/', $doc, $found);
        self::assertSame(
            0,
            $hits,
            'docs/config-schema.json carries current-tense schema-version claims: '
            . implode(', ', array_slice($found[0], 0, 5))
            . ' — this file documents the live surface; sweep to the versionless posture'
        );
    }

    /**
     * @param non-empty-string $relativePath
     */
    private static function readDoc(string $relativePath): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relativePath;
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Schema-contract doc missing: {$path}");
        }

        return $contents;
    }

    /**
     * The backtick-quoted first column of every table row between the two
     * markers, in document order. Header/separator rows name bare words
     * (Field, Key, Conditional key), never a backticked key, so the
     * pattern admits data rows only.
     *
     * @return list<string>
     */
    private static function tableFirstColumn(string $doc, string $startMarker, string $endMarker): array
    {
        $start = strpos($doc, $startMarker);
        $end = strpos($doc, $endMarker, $start === false ? 0 : $start);
        if ($start === false || $end === false || $end <= $start) {
            throw new RuntimeException("Doc anchor pair not found: '{$startMarker}' .. '{$endMarker}'");
        }

        $section = substr($doc, $start, $end - $start);
        $rows = preg_split('/\r?\n/', $section) ?: [];
        $keys = [];
        foreach ($rows as $row) {
            if (preg_match('/^\|\s*`([^`]+)`\s*\|/', $row, $cell) === 1) {
                $keys[] = $cell[1];
            }
        }
        if ($keys === []) {
            throw new RuntimeException("No table rows parsed under doc anchor '{$startMarker}'");
        }

        return $keys;
    }

    /**
     * Spelled-out counts one..twenty — the register the prose uses. An
     * unknown word fails loud (a future rewrite must extend this table,
     * never let the belt silently skip the claim).
     */
    private static function numberWord(string $word): int
    {
        $words = [
            'zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4,
            'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
            'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13,
            'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16,
            'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20,
        ];
        if (!isset($words[$word])) {
            throw new RuntimeException("Unrecognized number word in doc prose: '{$word}'");
        }

        return $words[$word];
    }
}
