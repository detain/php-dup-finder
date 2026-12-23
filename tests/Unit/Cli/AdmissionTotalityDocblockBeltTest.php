<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Cli;

use Phpdup\Cli\ConfigLoader;
use PHPUnit\Framework\TestCase;

/**
 * E-66 (php-dup-finder-once-054 + php-dup-finder-once-118): the admission
 * census as WRITTEN must equal the admission census as CODED.
 *
 * ConfigLoader's REFUSED_PER_DIRECTORY docblock states the whole partition
 * arithmetic of root-config admission — KNOWN_KEYS (N) = the A parents
 * shapeOverrides() admits + these R refused + the E dedicated era arms —
 * and once-118 caught exactly how that class of claim rots silently: the
 * shipped census read 65 = 10 + 45 + 10 while the rosters had already
 * grown to 66 = 10 + 46 + 10. PerDirOverrideBeltTest pins the constants
 * against EACH OTHER; this belt pins the PROSE against the constants, so
 * a drift on either side — a roster edited without the census, or a
 * census edited without a roster (the polite-fiction failure mode) —
 * reddens the suite instead of lying to the next reader.
 *
 * Nothing here is a copied number. The admitted set is PROBED:
 * shapeOverrides() runs once per KNOWN_KEYS member (through reflection)
 * and a key is admitted exactly when its single-key payload emerges
 * shaped. The era arms are the residual — KNOWN_KEYS minus the probed
 * admitted minus the refused roster — which is what "dedicated arms above
 * the roster check" means mechanically in discoverPerDirectoryOverrides().
 * Both name lists in the docblock are therefore checked against BEHAVIOR
 * in BOTH directions, never against another hand-maintained list.
 *
 * docs/PLUGINS.md carries two of these counts in prose (once-054's stale
 * ":53 count"); this belt pins them too, and enforces that the page never
 * points at a reviews/ path again — those reports are working records
 * that never ship, so a doc pointer into one is a dead pointer on arrival.
 *
 * Mutation teeth (proved when this step landed, /tmp scratch copies):
 * dropping one admitted spelling from the census list reddens the
 * admitted-vs-behavior arm, and dropping one key from the refused roster
 * without touching the docblock reddens the arithmetic arm — each alone,
 * rc recorded in the step report.
 */
final class AdmissionTotalityDocblockBeltTest extends TestCase
{
    /**
     * The refused-roster docblock, unwrapped to ONE normalized line so
     * prose can re-flow freely inside the grammar this belt parses.
     */
    private static function census(): string
    {
        $doc = (new \ReflectionClass(ConfigLoader::class))
            ->getReflectionConstant('REFUSED_PER_DIRECTORY')
            ?->getDocComment();
        self::assertIsString(
            $doc,
            'REFUSED_PER_DIRECTORY must carry a docblock — the admission census is its text.'
        );
        $lines = preg_split('/\R/', $doc) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            $line = trim((string) preg_replace(['/^\s*\/\*+/', '/\*+\s*$/', '/^\s*\*+\s?/'], '', $line));
            if ($line !== '') {
                $clean[] = $line;
            }
        }
        return implode(' ', $clean);
    }

    /**
     * @return list<string>
     */
    private static function roster(string $constant): array
    {
        $value = (new \ReflectionClass(ConfigLoader::class))->getConstants()[$constant] ?? null;
        self::assertIsArray($value, "ConfigLoader::{$constant} must be a readable array constant.");
        /** @var list<string> $value */
        return $value;
    }

    /**
     * Parse a "[a, b, c]" capture into its trimmed name list.
     *
     * @return list<string>
     */
    private static function parseList(string $raw): array
    {
        $names = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $n): bool => $n !== ''));
        return $names;
    }

    /**
     * Every KNOWN_KEYS member shapeOverrides() actually honors, probed
     * key-by-key: a single-key payload with a bool value (the one shape
     * every unconditional copy and both is_bool() arms admit) emerges
     * non-empty exactly for admitted keys.
     *
     * @return list<string>
     */
    private static function probeAdmitted(): array
    {
        $loader = new ConfigLoader();
        $method = new \ReflectionMethod(ConfigLoader::class, 'shapeOverrides');
        $admitted = [];
        foreach (self::roster('KNOWN_KEYS') as $key) {
            if ($method->invoke($loader, [$key => true]) !== []) {
                $admitted[] = $key;
            }
        }
        return $admitted;
    }

    public function testCensusGrammarIsPresent(): void
    {
        $text = self::census();
        self::assertSame(
            1,
            preg_match('/CENSUS: (\d+) of the (\d+) KNOWN_KEYS members/', $text, $census),
            'the refused-roster docblock must open with the pinned grammar'
            . ' "CENSUS: <refused> of the <total> KNOWN_KEYS members" (see this test for the contract).'
        );
        self::assertSame(
            1,
            preg_match(
                '/KNOWN_KEYS \((\d+)\) = the (\d+) parents shapeOverrides\(\) admits \[([^\]]*)\]'
                . ' \+ these (\d+) \+ the (\d+) with dedicated era arms above the roster check \[([^\]]*)\]/',
                $text,
                $equation
            ),
            'the refused-roster docblock must state the full equation "KNOWN_KEYS (N) = the A parents'
            . ' shapeOverrides() admits [list] + these R + the E with dedicated era arms above the roster'
            . ' check [list]" — both counts and both name lists are what this belt pins.'
        );
    }

    public function testCensusArithmeticMatchesTheConstants(): void
    {
        $text = self::census();
        self::assertSame(1, preg_match('/CENSUS: (\d+) of the (\d+) KNOWN_KEYS members/', $text, $census));
        self::assertSame(
            1,
            preg_match(
                '/KNOWN_KEYS \((\d+)\) = the (\d+) parents shapeOverrides\(\) admits \[([^\]]*)\]'
                . ' \+ these (\d+) \+ the (\d+) with dedicated era arms above the roster check \[([^\]]*)\]/',
                $text,
                $eq
            )
        );

        $known = self::roster('KNOWN_KEYS');
        $refused = self::roster('REFUSED_PER_DIRECTORY');
        $admittedDoc = self::parseList($eq[3]);
        $eraDoc = self::parseList($eq[6]);

        // Every cite of the same family must agree with the constants AND
        // with each other (the census states KNOWN twice, refused twice).
        self::assertSame(count($known), (int)$census[2], 'CENSUS header count for KNOWN_KEYS is false.');
        self::assertSame(count($known), (int)$eq[1], 'the equation header count for KNOWN_KEYS is false.');
        self::assertSame(count($refused), (int)$census[1], 'CENSUS header count for the refused roster is false.');
        self::assertSame(count($refused), (int)$eq[4], 'the equation count for the refused roster is false.');

        // The stated family sizes must equal the lists written beside them.
        self::assertSame(count($admittedDoc), (int)$eq[2], 'the census says a parent count its admitted list does not carry.');
        self::assertSame(count($eraDoc), (int)$eq[5], 'the census says an era-arm count its era list does not carry.');

        // The arithmetic itself: the three families must sum to the whole.
        self::assertSame(
            count($known),
            count($admittedDoc) + count($refused) + count($eraDoc),
            sprintf(
                'the census equation does not add up: %d admitted + %d refused + %d era arms != %d KNOWN_KEYS.',
                count($admittedDoc),
                count($refused),
                count($eraDoc),
                count($known)
            )
        );
    }

    public function testAdmittedListMatchesTheProbedBehaviorBothDirections(): void
    {
        $probed = self::probeAdmitted();
        $documented = self::parseList(self::documentedEquationPart(3));

        $unDocumented = array_values(array_diff($probed, $documented));
        $notAdmitted = array_values(array_diff($documented, $probed));
        self::assertSame(
            [],
            $unDocumented,
            'keys shapeOverrides() admits that the doc census omits: ' . implode(', ', $unDocumented)
            . ' — the census must name every admitted parent.'
        );
        self::assertSame(
            [],
            $notAdmitted,
            'keys the doc census calls admitted that shapeOverrides() does not emit for: '
            . implode(', ', $notAdmitted) . ' — a documented key not actually admitted is a polite fiction.'
        );
    }

    public function testEraArmsListMatchesTheResidualBothDirections(): void
    {
        $known = self::roster('KNOWN_KEYS');
        $refused = self::roster('REFUSED_PER_DIRECTORY');
        $residual = array_values(array_diff($known, self::probeAdmitted(), $refused));
        $documented = self::parseList(self::documentedEquationPart(6));

        sort($residual);
        $documentedSorted = $documented;
        sort($documentedSorted);
        self::assertSame(
            $residual,
            $documentedSorted,
            'the era-arms list must equal the partition residual (KNOWN_KEYS minus probed-admitted minus'
            . ' the refused roster) exactly, both directions — drift: documented '
            . implode(', ', array_diff($documentedSorted, $residual))
            . ' vs residual-only ' . implode(', ', array_diff($residual, $documentedSorted)) . '.'
        );
    }

    public function testPartitionIsDisjointAndDuplicateFree(): void
    {
        $known = self::roster('KNOWN_KEYS');
        $refused = self::roster('REFUSED_PER_DIRECTORY');
        $probed = self::probeAdmitted();
        $eraDoc = self::parseList(self::documentedEquationPart(6));
        $admittedDoc = self::parseList(self::documentedEquationPart(3));

        self::assertSame(count($known), count(array_unique($known)), 'KNOWN_KEYS carries a duplicate spelling.');
        self::assertSame(count($refused), count(array_unique($refused)), 'the refused roster carries a duplicate spelling.');
        self::assertSame($probed, array_values(array_unique($probed)), 'the admitted probe must be deterministic and duplicate-free.');

        self::assertSame([], array_values(array_intersect($admittedDoc, $eraDoc)), 'a key is census-listed as both admitted and era-armed.');
        self::assertSame([], array_values(array_intersect($probed, $refused)), 'a key is shapeOverrides()-admitted yet also refused-rostered.');
        self::assertSame([], array_values(array_intersect($eraDoc, $refused)), 'a key is census-listed as an era arm yet also in the refused roster.');
    }

    public function testPluginsPageCountsMatchTheRostersAndShipNoDeadReviewPointers(): void
    {
        $path = dirname(__DIR__, 3) . '/docs/PLUGINS.md';
        self::assertFileExists($path);
        $md = (string) file_get_contents($path);

        self::assertSame(
            1,
            preg_match('/(\d+) keys in `ConfigLoader::REFUSED_PER_DIRECTORY`/', $md, $m),
            'docs/PLUGINS.md must carry the pinned refused-roster count sentence (§1 Root-only).'
        );
        self::assertSame(
            count(self::roster('REFUSED_PER_DIRECTORY')),
            (int)$m[1],
            'docs/PLUGINS.md cites a refused-roster count that ConfigLoader::REFUSED_PER_DIRECTORY does not carry (once-054).'
        );

        self::assertSame(
            1,
            preg_match('/together with (\d+) more root-only keys refused by\s+dedicated era arms/', $md, $m),
            'docs/PLUGINS.md must carry the pinned era-arms count sentence (§1 Root-only).'
        );
        $eraCount = count(array_diff(
            self::roster('KNOWN_KEYS'),
            self::probeAdmitted(),
            self::roster('REFUSED_PER_DIRECTORY')
        ));
        self::assertSame(
            $eraCount,
            (int)$m[1],
            'docs/PLUGINS.md cites an era-arms count the admission partition does not carry (once-054).'
        );

        self::assertSame(
            0,
            substr_count($md, 'reviews/'),
            'docs/PLUGINS.md must not point at reviews/ paths — those lane reports are working records'
            . ' that never ship, so every such pointer is dead on arrival (once-054).'
        );
    }

    /**
     * Re-run the equation grammar and hand back one capture group.
     */
    private static function documentedEquationPart(int $group): string
    {
        self::assertSame(
            1,
            preg_match(
                '/KNOWN_KEYS \((\d+)\) = the (\d+) parents shapeOverrides\(\) admits \[([^\]]*)\]'
                . ' \+ these (\d+) \+ the (\d+) with dedicated era arms above the roster check \[([^\]]*)\]/',
                self::census(),
                $eq
            ),
            'the census equation grammar must exist before its name lists can be audited.'
        );
        return $eq[$group];
    }
}
