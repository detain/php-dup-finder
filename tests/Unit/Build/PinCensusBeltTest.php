<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Build;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * php-dup-finder-once-189 (E-80) — one sugarcraft pin census, derived once.
 *
 * Before this step the dev-master pin count was hand-typed into several
 * prose sites and had drifted into mutual contradiction at tip:
 *  - `.github/workflows/ci.yml` ("Validate composer.json" comment) claimed
 *    "the 16 direct SugarCraft deps";
 *  - `docs/CI.md` claimed "The sixteen direct `sugarcraft/*` deps";
 *  - composer.json's extra.phpdup.dependency-pinning rationale contradicted
 *    ITSELF: `minimum-stability` said "all 16 sugarcraft deps unresolvable"
 *    while `refresh` said "bump the 17 dev-master#<sha> refs" (and the
 *    `rationale` string counts a different thing — the 25 registered VCS
 *    repositories — as "25 sugarcraft/* VCS deps").
 *  - `docs/RELEASE.md` had already gone count-free at E-96 ("counts
 *    re-stale, the mechanism does not") and points at README as its venue.
 * The truth, derived from the manifest: at plan time 17 direct pins, 25 registered
 * repositories, 24 sugarcraft/* packages resolved by the tracked lock. E-86 dropped the
 * two zero-consumer pins (sugar-log, candy-ansi-inspect), so the live roster math is 15
 * direct pins / 25 repositories / 22 resolved; the dropped packages' repository
 * registrations stay registered as transitive-only lanes (like sugar-spring et al.), and
 * composer.json's extra.phpdup rationale strings are byte-pinned history (see below).
 *
 * Posture (E-96 F1 lesson: replacing a wrong number with a right one leaves
 * a stale-able number — so prose states the MECHANISM and this belt pins the
 * NUMBER):
 *  - ci.yml, docs/CI.md and docs/RELEASE.md carry no pin-count phrase at all
 *    (digit or spelled) and name this file as the census; enforced by
 *    testProseSitesAreCountFree.
 *  - README.md is the single designated count venue (the docs/RELEASE.md
 *    pointer names it); testReadmeNumberAgreesWithDerivedCensus asserts its
 *    digit equals the census derived here.
 *  - composer.json's stale figures sit in extra.phpdup strings, which are
 *    inside the composer.lock content-hash surface — proved in-lane on
 *    composer 2.10.1: editing those strings flips `composer validate
 *    --check-lock` from rc 0 to rc 2, while editing description or suggest,
 *    or adding a top-level "//" comment key, keeps rc 0 and the same
 *    content-hash. No lane may move the hash (no composer runs against the
 *    checkout), so that block is a DISCLOSED COMPROMISE: the belt byte-pins
 *    its current shape and fails loud on a half-rewritten figure. A lane
 *    annotation on composer.json is equally impossible: the hash-neutral
 *    top-level "//" key passes --check-lock but breaks the ci.yml
 *    "Validate composer.json" leg, whose `composer validate --strict` filter
 *    admits only commit-ref bullets and reports "//" as "The property // is
 *    not defined and the definition does not allow additional properties"
 *    (proved in-lane; the draft was reverted for exactly this). composer.json
 *    therefore ships BYTE-IDENTICAL and the belt carries the full census
 *    story. The sanctioned end state is composer.json count-free too —
 *    landed together with a reviewed composer.lock refresh.
 *  - `.github/dependabot.yml` carries a fifth stale figure ("the 16
 *    sugarcraft ..."); it is outside this step's file locks, is NOT
 *    silently whitelisted, and is reported for the lane that owns it.
 *
 * The rosters below are the single sanctioned home of the numbers: a pin
 * refresh means moving the pins AND the matching roster in one reviewed
 * commit — the "bump deliberately, never silently" policy made mechanical.
 * All file access is read-only: the belt parses the manifest and the docs,
 * it never invokes composer and never writes to the checkout.
 */
final class PinCensusBeltTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../';

    /**
     * The reviewed direct-pin census: every root-require entry frozen to
     * `dev-master#<sha>`. Names sorted; the count is count() of this roster.
     *
     * @var list<string>
     */
    private const DIRECT_PIN_ROSTER = [
        'sugarcraft/sugar-async',
        'sugarcraft/sugar-charts',
        'sugarcraft/sugar-cli',
        'sugarcraft/sugar-colorprofile',
        'sugarcraft/sugar-core',
        'sugarcraft/sugar-flexbox',
        'sugarcraft/sugar-forms',
        'sugarcraft/sugar-mouse',
        'sugarcraft/sugar-navstack',
        'sugarcraft/sugar-overlay',
        'sugarcraft/sugar-quickpick',
        'sugarcraft/sugar-style',
        'sugarcraft/sugar-table',
        'sugarcraft/sugar-toast',
        'sugarcraft/sugar-widgets',
    ];

    /**
     * The reviewed repository census: every sugarcraft/* VCS entry
     * registered for resolution (direct pins plus transitive-only lanes;
     * sugar-dashboard is registered but resolves nowhere in today's graph).
     *
     * @var list<string>
     */
    private const REPOSITORY_ROSTER = [
        'sugarcraft/candy-ansi-inspect',
        'sugarcraft/sugar-ansi-parser',
        'sugarcraft/sugar-async',
        'sugarcraft/sugar-cellbuffer',
        'sugarcraft/sugar-charts',
        'sugarcraft/sugar-cli',
        'sugarcraft/sugar-colorprofile',
        'sugarcraft/sugar-constraints',
        'sugarcraft/sugar-core',
        'sugarcraft/sugar-dashboard',
        'sugarcraft/sugar-flexbox',
        'sugarcraft/sugar-forms',
        'sugarcraft/sugar-fuzzy',
        'sugarcraft/sugar-input',
        'sugarcraft/sugar-log',
        'sugarcraft/sugar-mouse',
        'sugarcraft/sugar-navstack',
        'sugarcraft/sugar-overlay',
        'sugarcraft/sugar-pty',
        'sugarcraft/sugar-quickpick',
        'sugarcraft/sugar-spring',
        'sugarcraft/sugar-style',
        'sugarcraft/sugar-table',
        'sugarcraft/sugar-toast',
        'sugarcraft/sugar-widgets',
    ];

    /**
     * The reviewed resolved census: sugarcraft/* packages the tracked
     * composer.lock resolves (direct pins + the transitive-only legs the
     * registered repos feed). Refreshed together with the lock, one commit.
     */
    private const RESOLVED_SUGARCRAFT_COUNT = 22;

    /**
     * composer.json's dependency-pinning rationale, byte-pinned as the
     * disclosed compromise (content-hash law, docblock above): after E-86's drop of the
     * two zero-consumer pins, one of these three frozen figures stays true as stated (25
     * registered repositories); both direct-pin figures now read as history (`refresh`
     * says 17 where 15 remain; `minimum-stability` carries the once-189 "all 16"
     * contradiction against them). E-86's sanctioned lock refresh removed requires, it did
     * not rewrite this rationale, so the belt still pins the whole shape verbatim; the
     * moment any one string is reworded on its own, the compromise check fails loud. The
     * live numbers live in this file's rosters; the count-free end state stays open
     * (compromise branch below).
     *
     * @var list<string>
     */
    private const COMPOSER_PINNED_HASH_FROZEN_FIGURES = [
        'None of the 25 sugarcraft/* VCS deps publish stable semver tags',
        "flipping to 'stable' would make all 16 sugarcraft deps unresolvable",
        'bump the 17 dev-master#<sha> refs deliberately (one reviewed commit), never silently;',
    ];

    /**
     * A pin-count phrase: a number (digit or spelled, up to "twenty-five")
     * sitting directly in front of "direct" and/or the counted thing
     * (sugarcraft / dev-master#<sha>). The lookbehind keeps version ids
     * (once-S127, S11) and path fragments out of the net; only numbers that
     * COUNT pins/sugarcraft-refs are the class this belt retires.
     */
    private const PIN_COUNT_PHRASE =
        "/(?<![\\w\\/\\-])(?:\\d{1,3}|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|"
        . 'thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty(?:[-\s]five)?)'
        . '\s+(?:direct\s+)?[`"\x27]?(?:sugarcraft|dev-master)/i';

    /**
     * Prose sites that must stay count-free (the mechanism carries them;
     * this belt carries the numbers).
     *
     * @var list<string>
     */
    private const COUNT_FREE_SITES = [
        '.github/workflows/ci.yml',
        'docs/CI.md',
        'docs/RELEASE.md',
    ];

    /**
     * @return array<string, string> package name => exact dev-master#<sha> constraint
     */
    private static function derivedDirectPins(): array
    {
        $pins = [];
        foreach (self::manifest()['require'] as $name => $constraint) {
            if (preg_match('/^dev-master#([0-9a-f]{40})$/', (string) $constraint, $m) === 1) {
                $pins[(string) $name] = $m[1];
            }
        }
        return $pins;
    }

    /**
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        $file = self::ROOT . 'composer.json';
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded)) {
            throw new RuntimeException("composer.json at {$file} does not decode — the census cannot run.");
        }
        return $decoded;
    }

    public function testDirectPinCensusIsDerivedFromTheManifestAndMatchesTheReviewedRoster(): void
    {
        $pins = self::derivedDirectPins();
        $names = array_keys($pins);
        sort($names);

        self::assertSame(
            self::DIRECT_PIN_ROSTER,
            $names,
            sprintf(
                'derived %d direct dev-master#<sha> pins in require; reviewed roster carries %d. '
                . 'A pin move must land with the PinCensusBeltTest roster in the same commit.',
                count($names),
                count(self::DIRECT_PIN_ROSTER)
            )
        );

        $devPins = [];
        foreach ((self::manifest()['require-dev'] ?? []) as $name => $constraint) {
            if (preg_match('/^dev-master#/', (string) $constraint) === 1) {
                $devPins[] = (string) $name;
            }
        }
        self::assertSame(
            [],
            $devPins,
            'the census is require-only by design: no require-dev entry may carry a dev-master#<sha> pin '
            . '(the dev toolchain floats on reviewed constraints; naming these would break the roster math)'
        );
    }

    public function testRepositoryCensusIsRegisteredVcsSugarcraftAndCoversEveryDirectPin(): void
    {
        $repos = self::manifest()['repositories'];
        self::assertIsArray($repos);

        $names = [];
        foreach ($repos as $repo) {
            self::assertSame('vcs', $repo['type'] ?? null, 'every registered repo must be vcs: ' . ($repo['url'] ?? '?'));
            self::assertSame(
                1,
                preg_match('#^https://github\.com/sugarcraft/([a-z0-9\-]+)$#', (string) ($repo['url'] ?? ''), $m),
                'every registered repo must be a github.com/sugarcraft/<pkg> URL: ' . ($repo['url'] ?? '?')
            );
            $names[] = 'sugarcraft/' . $m[1];
        }
        sort($names);
        self::assertSame(
            self::REPOSITORY_ROSTER,
            $names,
            sprintf(
                'derived %d registered sugarcraft VCS repositories; reviewed roster carries %d. '
                . 'A repo registration move must land with the PinCensusBeltTest roster in the same commit.',
                count($names),
                count(self::REPOSITORY_ROSTER)
            )
        );

        $unregistered = array_diff(array_keys(self::derivedDirectPins()), $names);
        self::assertSame(
            [],
            array_values($unregistered),
            'every direct pin must have a registered repository or composer cannot resolve it'
        );
    }

    public function testTrackedLockResolvesEveryDirectPinAtItsPinnedRef(): void
    {
        $lockFile = self::ROOT . 'composer.lock';
        $lock = json_decode((string) file_get_contents($lockFile), true);
        self::assertIsArray($lock, 'composer.lock must decode for the resolved census to run');

        $sugarcraft = [];
        foreach ($lock['packages'] as $package) {
            if (strpos((string) $package['name'], 'sugarcraft/') === 0) {
                $sugarcraft[(string) $package['name']] = (string) ($package['source']['reference'] ?? '');
            }
        }

        self::assertSame(
            self::RESOLVED_SUGARCRAFT_COUNT,
            count($sugarcraft),
            sprintf(
                'the tracked lock resolves %d sugarcraft/* packages; reviewed resolved census is %d. '
                . 'Refresh this number together with composer.lock in one reviewed commit.',
                count($sugarcraft),
                self::RESOLVED_SUGARCRAFT_COUNT
            )
        );

        foreach ($sugarcraft as $name => $reference) {
            self::assertSame(
                1,
                preg_match('/^[0-9a-f]{40}$/', $reference),
                "lock entry {$name} must resolve to a 40-hex source ref, got '{$reference}' — "
                . 'the whole recorded-hash compromise dies if any sugarcraft resolve floats'
            );
        }

        foreach (self::derivedDirectPins() as $name => $sha) {
            self::assertArrayHasKey($name, $sugarcraft, "direct pin {$name} missing from the tracked lock");
            self::assertSame(
                $sha,
                $sugarcraft[$name],
                "the tracked lock resolves {$name} at {$sugarcraft[$name]} but the manifest pins {$sha} — "
                . 'the lock and the root pins disagree (once-189 class: drift nobody can see without a census)'
            );
        }
    }

    public function testProseSitesAreCountFree(): void
    {
        $offenders = [];
        foreach (self::COUNT_FREE_SITES as $site) {
            $path = self::ROOT . $site;
            $lines = explode("\n", (string) file_get_contents($path));
            foreach ($lines as $number => $line) {
                if (preg_match(self::PIN_COUNT_PHRASE, $line) === 1) {
                    $offenders[] = sprintf('%s:%d: %s', $site, $number + 1, trim($line));
                }
            }
        }
        self::assertSame(
            [],
            $offenders,
            "pin-count phrases do not belong in prose sites — they re-stale (once-189). State the mechanism "
            . "and let this belt carry the number:\n  " . implode("\n  ", $offenders)
        );
    }

    public function testReadmeNumberAgreesWithDerivedCensus(): void
    {
        $readme = (string) file_get_contents(self::ROOT . 'README.md');
        self::assertSame(
            1,
            preg_match('/are (\d+) `dev-master#<sha>` pins/', $readme, $m),
            'README.md is the designated count venue (the docs/RELEASE.md pointer names it) — '
            . 'if its sentence moved, point the pointer at this belt instead and land that edit too'
        );
        self::assertSame(
            (string) count(self::derivedDirectPins()),
            $m[1],
            'README.md hand-types the direct-pin count; it must equal the census derived from composer.json'
        );
    }

    public function testComposerPinningRationaleIsPinnedCompromiseOrCountFree(): void
    {
        $pinning = self::manifest()['extra']['phpdup']['dependency-pinning'] ?? null;
        self::assertIsArray($pinning, 'composer.json extra.phpdup.dependency-pinning must exist for the census story');
        $haystack = '';
        foreach ($pinning as $value) {
            $haystack .= (is_string($value) ? $value : (string) json_encode($value)) . "\n";
        }

        $carried = 0;
        foreach (self::COMPOSER_PINNED_HASH_FROZEN_FIGURES as $figure) {
            if (strpos($haystack, $figure) !== false) {
                $carried++;
            }
        }

        if ($carried === count(self::COMPOSER_PINNED_HASH_FROZEN_FIGURES)) {
            // Disclosed compromise (E-80): the frozen figures ride on because they sit in
            // hash-relevant extra.phpdup strings and no lane may move the lock hash.
            // The true numbers live in this file's rosters; prose sites must not repeat them.
            // Pass quietly — see the class docblock and reviews/exec/E-80.impl.md.
            return;
        }

        self::assertSame(
            0,
            $carried,
            sprintf(
                'composer.json dependency-pinning carries %d of %d byte-pinned hash-frozen figure strings — a '
                . 'half-rewritten rationale is the once-189 contradiction re-forming. Land either the '
                . 'compromise verbatim or (with a sanctioned composer.lock refresh) all three count-free.',
                $carried,
                count(self::COMPOSER_PINNED_HASH_FROZEN_FIGURES)
            )
        );

        // Posture "count-free": the sanctioned end state. Any pin-count phrase that
        // reappears in the rationale is loud here (same rule as the prose sites).
        foreach ($pinning as $key => $value) {
            self::assertSame(
                0,
                preg_match(self::PIN_COUNT_PHRASE, (string) $value),
                "composer.json dependency-pinning.{$key} carries a pin-count phrase again — "
                . 'state the mechanism; this belt pins the number'
            );
        }
    }
}
