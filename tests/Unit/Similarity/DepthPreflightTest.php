<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Similarity;

use PhpParser\Node;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Similarity\AptedDistance;
use Phpdup\Similarity\TreeEditDistance;
use Phpdup\Util\AstSerializer;
use PHPUnit\Framework\TestCase;

/**
 * engine-S15 (php-dup-finder-engine-017) entry-pin battery.
 *
 * The four recursive walks (AptedDistance's flatten/ted pair,
 * Normalizer::copyNode, AstSerializer::walk, IrLifter::liftNode — the
 * last pinned in tests/Unit/Ir/IrLifterDepthTest.php) must each defend
 * THEMSELVES at their public entry: a past-budget input returns the
 * decoder's refuse value (or the documented loud failure) without the
 * C-stack recursion ever being entered. The two test dirs mirror the
 * step's lock set; the serializer/clone pins live here so the whole
 * shared-budget story is pinned in one lock-respecting place.
 *
 * Budget contract under test: ONE shared constant
 * (CacheBlob::MAX_DEPTH) cited by all four pre-flights — no private
 * depth budgets (grep census pinned below).
 */
final class DepthPreflightTest extends TestCase
{
    /** Past the measured crash zone (2001 levels serialise, 4001 do not). */
    private const HOSTILE_LEVELS = 4000;

    /** Under the shared budget of 1000 — must stay accepted. */
    private const BUDGET_LEVELS = 900;

    /** Small enough for the full (band-limited) DP to stay a test-speed affair. */
    private const SMALL_LEVELS = 50;

    private static function chain(int $levels): Node\Expr\ArrayDimFetch
    {
        $node = new Node\Expr\Variable('v');
        for ($i = 0; $i < $levels; $i++) {
            $node = new Node\Expr\ArrayDimFetch($node, new Node\Scalar\Int_($i));
        }
        return $node;
    }

    public function testSimilarityRefusesPastBudgetPairWithoutReachingRecursion(): void
    {
        $a = self::chain(self::HOSTILE_LEVELS);
        $b = self::chain(self::HOSTILE_LEVELS);
        $d = new AptedDistance();

        // Cold refusal: REFUSE grammar — the exact skip value
        // Clusterer/PairScoreWorker already treat as "no edge".
        $cold = $d->similarity($a, $b, 0.0);
        self::assertSame(AptedDistance::REFUSE, $cold);
        self::assertSame(1, $d->diagnostics()['gate'], 'depth refusal is a gate refusal');

        // Warm repetition: same gate, same value — memoised verdict,
        // never a memo serving an answer the cold path would refuse.
        $warm = $d->similarity($a, $b, 0.0);
        self::assertSame($cold, $warm);
        self::assertSame(2, $d->diagnostics()['gate']);

        // A deep side alone trips the gate (either argument defends).
        $flat = new Node\Expr\Variable('w');
        self::assertSame(AptedDistance::REFUSE, $d->similarity($flat, $a, 0.0));
        self::assertSame(AptedDistance::REFUSE, $d->similarity($a, $flat, 0.0));
    }

    public function testFacadeSimilarityRefusesToo(): void
    {
        // The acceptance names TreeEditDistance::similarity — the public
        // facade must inherit AptedDistance's self-defence verbatim.
        $a = self::chain(self::HOSTILE_LEVELS);
        $b = self::chain(self::HOSTILE_LEVELS);
        self::assertSame(AptedDistance::REFUSE, (new TreeEditDistance())->similarity($a, $b, 0.0));
    }

    public function testSimilarityStillComputesUnderBudget(): void
    {
        // Non-vacuity: the gate is not an always-refuse. A pair inside
        // the shared budget CacheBlob::MAX_DEPTH must run the real DP
        // (kept at 50 levels: this pin proves the gate stays silent, not
        // DP throughput — the 900-level shapes below only do linear
        // walks and their own recursion).
        $a = self::chain(self::SMALL_LEVELS);
        $b = self::chain(self::SMALL_LEVELS);
        $d = new AptedDistance();
        $sim = $d->similarity($a, $b, 0.99);
        self::assertGreaterThanOrEqual(0.99, $sim);
        self::assertSame(0, $d->diagnostics()['gate'], 'under-budget pairs never touch the refusal gate');
    }

    public function testTokensRefusesPastBudgetAndServesUnderBudget(): void
    {
        // Documented failure: loud throw (a silent empty list would
        // forge hashes), with the shared budget named in the message.
        try {
            AstSerializer::tokens(self::chain(self::HOSTILE_LEVELS));
            self::fail('expected RuntimeException refusal');
        } catch (\RuntimeException $e) {
            self::assertMatchesRegularExpression('/CacheBlob::MAX_DEPTH/', $e->getMessage());
        }

        // 900 ArrayDimFetch frames × 2 tokens + 900 Int_ leaves + 1 Variable.
        $tokens = AstSerializer::tokens(self::chain(self::BUDGET_LEVELS));
        self::assertCount(2701, $tokens);
    }

    public function testDeepCloneRefusesPastBudgetAndClonesUnderBudget(): void
    {
        try {
            Normalizer::deepClone(self::chain(self::HOSTILE_LEVELS));
            self::fail('expected RuntimeException refusal');
        } catch (\RuntimeException $e) {
            self::assertMatchesRegularExpression('/CacheBlob::MAX_DEPTH/', $e->getMessage());
        }

        $orig = self::chain(self::BUDGET_LEVELS);
        $clone = Normalizer::deepClone($orig);
        self::assertNotSame($orig, $clone);
        self::assertInstanceOf(Node\Expr\ArrayDimFetch::class, $clone);
        self::assertSame(AstSerializer::nodeCount($orig), AstSerializer::nodeCount($clone));
    }

    public function testOneSharedBudgetConstantAcrossAllFourPreFlights(): void
    {
        $root = dirname(__DIR__, 3);
        $files = [
            'src/Similarity/AptedDistance.php',
            'src/Normalization/Normalizer.php',
            'src/Util/AstSerializer.php',
            'src/Ir/IrLifter.php',
        ];
        foreach ($files as $file) {
            $src = (string) file_get_contents($root . '/' . $file);
            self::assertMatchesRegularExpression(
                '/CacheBlob::MAX_DEPTH/',
                $src,
                "$file must cite the ONE shared depth budget (acceptance 2)"
            );
        }

        // ...and nobody minted a private copy of it.
        $declarations = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src')) as $f) {
            if ($f->isFile() && $f->getExtension() === 'php'
                && preg_match('/const MAX_DEPTH\b/', (string) file_get_contents($f->getPathname())) === 1) {
                $declarations[] = $f->getPathname();
            }
        }
        self::assertSame([$root . '/src/Parsing/CacheBlob.php'], $declarations);
        self::assertSame(1000, CacheBlob::MAX_DEPTH);
    }
}
