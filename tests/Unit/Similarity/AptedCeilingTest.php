<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Similarity;

use PhpParser\Node;
use Phpdup\Clustering\Clusterer;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Similarity\AptedDistance;
use Phpdup\Similarity\TreeEditDistance;
use Phpdup\Util\AstSerializer;
use PHPUnit\Framework\TestCase;

/**
 * eng-05 (php-dup-finder-engine-007, ceiling half) — the APTED
 * self-defence node-count ceiling.
 *
 * AptedDistance::similarity() used to run its O(n·m) DP on ANY pair the
 * caller handed it: the per-pair max_ted_size gate lives in the ENGINES
 * (Clusterer / PairScoreWorker) and is CONFIG — a raised knob admits
 * monsters the decoder has no obligation to survive. A near-identical
 * pair above the ceiling pays the full key-root cross-product (the
 * treedist grid materialises a whole m-wide row per substituted node —
 * quadratic memory on top of quadratic time) and has measured past
 * 120 s / fatal RSS on the lane box (see eng-05.impl.md before/after
 * echoes). The decoder now refuses above MAX_NODES with a COUNTED
 * pre-DP gate refusal, before any DP allocation.
 *
 * Proven here:
 *   (a) the constant IS the derivation — MAX_NODES == 4× the engine
 *       default cap, and the default extraction ceiling (800) sits
 *       fourfold under it (the inertness triangle: default postures
 *       never see the ceiling fire, so every golden and in-cap verdict
 *       stays bit-identical);
 *   (b) an over-cap near-identical REAL pair (parsed, normalised,
 *       ~3.4k nodes per member — the finding's explosion shape) is
 *       refused in well under 1 s, counted through
 *       diagnostics()['gate'], and NEVER primes the tuple memo — the
 *       refusal rides before every DP allocation;
 *   (c) cold and warm entries run the same gate (engine-S09 r1 law):
 *       the second call refuses identically with no memo bypass;
 *   (d) the public facade TreeEditDistance::similarity() inherits the
 *       defence verbatim (the CLI's fork lane scores through it —
 *       PairScoreWorker needed NO edit to gain the ceiling);
 *   (e) strict '>' boundary through the maxNodes seam: a pair with a
 *       member AT maxNodes still scores, a pair ABOVE it is refused,
 *       and in-cap scores are bit-identical to the uncapped twin
 *       (the ceiling adds nothing to any verdict below it);
 *   (f) maxNodes < 1 is refused at construction (0 or negative would
 *       gate every pair — same house voice as max_ted_size).
 *
 * The seam (constructor default self::MAX_NODES) exists so (e) can pin
 * the exact boundary at test speed; every production call site
 * constructs bare and gets the constant.
 */
final class AptedCeilingTest extends TestCase
{
    /**
     * realPair(40) measures ~728 canonical nodes in this house (~18.2
     * per unit); 185 units lands ~3.4k — over the 3200 ceiling by a
     * working margin, with one extra guard on B keeping the pair
     * near-identical (the shape whose DP never early-aborts: cost
     * stays inside the band, so the pre-fix run pays the WHOLE grid).
     */
    private const OVER_CAP_UNITS = 185;

    /**
     * @var array{0: Node, 1: Node}|null lazily built big pair (parse ~3.7k lines twice)
     */
    private static ?array $overCapPair = null;

    // ------------------------------------------------------------------
    // (a) The derivation
    // ------------------------------------------------------------------

    public function testCeilingIsTheFourfoldDefaultTedCap(): void
    {
        $this->assertSame(800, Clusterer::DEFAULT_MAX_TED_SIZE, 'drift witness for the derivation below');
        $this->assertSame(4 * Clusterer::DEFAULT_MAX_TED_SIZE, AptedDistance::MAX_NODES);
        $this->assertSame(3200, AptedDistance::MAX_NODES);

        // One source of truth for the constructor default: bare
        // construction IS the constant.
        $param = (new \ReflectionParameter([AptedDistance::class, '__construct'], 'maxNodes'));
        $this->assertSame(AptedDistance::MAX_NODES, $param->getDefaultValue());

        // Inertness triangle: the default extraction ceiling equals the
        // default TED cap, so no default-posture block can reach the
        // ceiling — the whole golden corpus sits fourfold under it.
        $configDefaults = new \Phpdup\Cli\Config(paths: ['/x'], exclude: []);
        $this->assertSame(800, $configDefaults->maxBlockSize);
        $this->assertLessThanOrEqual(
            intdiv(AptedDistance::MAX_NODES, 4),
            $configDefaults->maxBlockSize,
            'the default extraction ceiling must stay at or under MAX_NODES/4',
        );
    }

    // ------------------------------------------------------------------
    // (b)+(c) Over-cap near-identical real pair: refused, counted, cheap
    // ------------------------------------------------------------------

    private function overCapPair(): array
    {
        if (self::$overCapPair === null) {
            self::$overCapPair = $this->buildNearIdenticalPair(self::OVER_CAP_UNITS);
        }
        return self::$overCapPair;
    }

    /**
     * Two near-identical real functions pushed through the actual
     * parse → extract → normalise pipeline (the builder idiom from
     * TedSizeGateTest scaled up). B carries ONE extra guard so the
     * pair is not an exact clone (an exact clone would never reach
     * APTED) while the structural delta stays tiny — the explosion
     * texture: budget band never saturates, so every key-root pair is
     * paid.
     *
     * @return array{0: Node, 1: Node} the two canonical trees
     */
    private function buildNearIdenticalPair(int $units): array
    {
        $mk = static function (string $tag, bool $extra) use ($units): string {
            $code = "<?php\nfunction probe_{$tag}(\$p) {\n";
            for ($i = 0; $i < $units; $i++) {
                $code .= "    \$m{$tag}_{$i} = strlen(\$p) + {$i}; if (\$m{$tag}_{$i} > {$i}) { \$out[] = 'v{$tag}_{$i}'; }\n";
            }
            if ($extra) {
                $code .= "    if (\$p) { \$extraGuard = 1; }\n";
            }
            $code .= "    return \$out ?? [];\n}\n";
            return $code;
        };
        $parser    = new AstParser();
        $extractor = new BlockExtractor(minSize: 1, maxSize: 100000);
        $trees     = [];
        foreach (['A', 'B'] as $tag) {
            $stmts = $parser->parseCode($mk($tag, $tag === 'B'));
            $this->assertNotNull($stmts);
            $block = $extractor->extract("probe_{$tag}.php", $stmts)[0];
            (new Normalizer('aggressive'))->normalize($block);
            $this->assertNotNull($block->canonical);
            $trees[] = $block->canonical;
        }
        return [$trees[0], $trees[1]];
    }

    public function testOverCapNearIdenticalRealPairRefusesCountedAndCheap(): void
    {
        [$a, $b] = $this->overCapPair();
        $na = AstSerializer::nodeCount($a);
        $nb = AstSerializer::nodeCount($b);
        $this->assertGreaterThan(AptedDistance::MAX_NODES, $na, 'fixture must be over the ceiling');
        $this->assertGreaterThan(AptedDistance::MAX_NODES, $nb, 'fixture must be over the ceiling');

        $d    = new AptedDistance();
        $t0   = microtime(true);
        $sim  = $d->similarity($a, $b, 0.85);
        $wall = microtime(true) - $t0;

        $this->assertSame(AptedDistance::REFUSE, $sim, 'over-cap pair must refuse, never a laundered number');
        $this->assertLessThan(1.0, $wall, 'the refusal is O(nodes) — the pre-fix grid paid minutes here');

        $diag = $d->diagnostics();
        $this->assertSame(1, $diag['gate'], 'the ceiling refusal is COUNTED (engine-S09 LOW-3 seam)');
        $this->assertSame(0, $diag['band'], 'nothing entered the DP, so the band cannot refuse');
        $this->assertSame(0, $diag['cold'], 'no tuple may be computed — refusal rides BEFORE DP allocation');
        $this->assertSame(0, $diag['hits'], 'no tuple may be read either');
        $this->assertFalse($d->hasMemoisedInputs($a), 'the DP-input memo must stay unprimed');
        $this->assertFalse($d->hasMemoisedInputs($b), 'the DP-input memo must stay unprimed');
    }

    public function testCeilingRefusalIsIdenticalColdAndWarm(): void
    {
        // engine-S09 r1 MEDIUM-1 law extended to the ceiling: every entry
        // path runs the same gate. countOf() is memoised, so the warm
        // repeat is an O(1) probe followed by the same refusal.
        [$a, $b] = $this->overCapPair();
        $d = new AptedDistance();

        $cold = $d->similarity($a, $b, 0.85);
        $warm = $d->similarity($a, $b, 0.85);

        $this->assertSame(AptedDistance::REFUSE, $cold);
        $this->assertSame($cold, $warm, 'the warm path must not serve what the cold path refused');
        $this->assertSame(2, $d->diagnostics()['gate'], 'both entries ran the shared ceiling gate');
    }

    public function testOneOverCapMemberRefusesEitherSide(): void
    {
        // The ceiling is per-tree max(), not sum — a big side alone
        // trips it, argument order irrelevant (the finding's asymmetry
        // survival: a monster paired with its twin-minus-a-guard).
        [$bigA, $bigB] = $this->overCapPair();
        $small = new Node\Stmt\Expression(new Node\Expr\Variable('s'));

        $d1 = new AptedDistance();
        $this->assertSame(AptedDistance::REFUSE, $d1->similarity($bigA, $small, 0.85));
        $d2 = new AptedDistance();
        $this->assertSame(AptedDistance::REFUSE, $d2->similarity($small, $bigB, 0.85));
        $this->assertSame(1, $d1->diagnostics()['gate']);
        $this->assertSame(1, $d2->diagnostics()['gate']);
    }

    // ------------------------------------------------------------------
    // (d) The facade — the CLI's fork lane rides this venue
    // ------------------------------------------------------------------

    public function testFacadeSimilarityInheritsTheCeiling(): void
    {
        // PairScoreWorker and Clusterer both score through this facade
        // (via TreeEditDistance → AptedDistance), so the self-defence
        // binds on the fork leg without a single edit to Parallel/.
        [$a, $b] = $this->overCapPair();
        $t0    = microtime(true);
        $value = (new TreeEditDistance())->similarity($a, $b, 0.85);
        $wall  = microtime(true) - $t0;

        $this->assertSame(AptedDistance::REFUSE, $value);
        $this->assertLessThan(1.0, $wall);
    }

    // ------------------------------------------------------------------
    // (e) Exact boundary through the seam (test speed, strict '>')
    // ------------------------------------------------------------------

    /**
     * Flat function-body tree of an EXACT node count: the root leg is
     * 2 nodes (Function_ + its name Identifier — php-parser has no
     * Program node class), then $exprs expression-statements (Variable
     * child included, 2 each) plus $nops (1 each). Any count ≥ 2 is
     * reachable. ONE variable name is shared (labelOf carries the raw
     * name) so the variant pair differs only STRUCTURALLY — a small
     * in-band edit cost — instead of paying a substitution per head
     * node.
     */
    private function programOf(int $nodeCount): Node\Stmt\Function_
    {
        $rest  = $nodeCount - 2;
        $exprs = intdiv($rest, 2);
        $nops  = $rest - 2 * $exprs;
        $stmts = [];
        for ($i = 0; $i < $exprs; $i++) {
            $stmts[] = new Node\Stmt\Expression(new Node\Expr\Variable('v'));
        }
        for ($i = 0; $i < $nops; $i++) {
            $stmts[] = new Node\Stmt\Nop();
        }
        $fn = new Node\Stmt\Function_('probe', ['stmts' => $stmts]);
        $this->assertSame($nodeCount, AstSerializer::nodeCount($fn), 'builder arithmetic');
        return $fn;
    }

    /**
     * A same-size sibling variant: one Expression's 2 nodes become
     * 2 Nops further down — equal total count, structurally different,
     * edit cost small and inside the band so a score (not a band
     * refusal) comes back.
     */
    private function variantOf(int $nodeCount): Node\Stmt\Function_
    {
        $rest  = $nodeCount - 2;
        $exprs = intdiv($rest, 2) - 1;
        $nops  = $rest - 2 * $exprs;
        $stmts = [];
        for ($i = 0; $i < $exprs; $i++) {
            $stmts[] = new Node\Stmt\Expression(new Node\Expr\Variable('v'));
        }
        for ($i = 0; $i < $nops; $i++) {
            $stmts[] = new Node\Stmt\Nop();
        }
        $fn = new Node\Stmt\Function_('probe', ['stmts' => $stmts]);
        $this->assertSame($nodeCount, AstSerializer::nodeCount($fn), 'builder arithmetic');
        return $fn;
    }

    public function testAtCapPairStillScoresUnderTheSeamCeiling(): void
    {
        // Strict '>' posture at the seam level: a pair whose members sit
        // exactly ON the ceiling enters the DP and scores — the ceiling
        // never gates the cap itself (mirrors the engines' own strict->
        // posture, testSizeExactlyAtCapIsNotGated).
        $cap  = 24;
        $d    = new AptedDistance(maxNodes: $cap);
        $sim  = $d->similarity($this->programOf($cap), $this->variantOf($cap), 0.5);

        $this->assertGreaterThan(0.0, $sim, 'an at-cap pair must reach a real score');
        $this->assertLessThan(1.0, $sim, 'the variant pair is not an exact clone');
        $this->assertSame(0, $d->diagnostics()['gate'], 'the ceiling stayed silent at the cap');
    }

    public function testJustOverCapRefusesUnderTheSeamCeiling(): void
    {
        $cap = 24;
        $d   = new AptedDistance(maxNodes: $cap);

        $sim = $d->similarity($this->programOf($cap + 1), $this->variantOf($cap + 1), 0.5);

        $this->assertSame(AptedDistance::REFUSE, $sim, 'cap+1 must refuse while cap scores');
        $this->assertSame(1, $d->diagnostics()['gate']);
        $this->assertSame(0, $d->diagnostics()['band'], 'refused before the DP, not by it');
    }

    public function testInCapVerdictsAreBitIdenticalToTheUncappedTwin(): void
    {
        // The ceiling adds NOTHING to in-cap scoring: for a ladder of
        // sizes and thresholds all at-or-under the seam cap, the capped
        // decoder and an effectively-uncapped twin return the same
        // float, bit for bit (this is the golden zero-diff guarantee in
        // miniature — production pairs ≤ 800 sit fourfold under 3200).
        $capped   = new AptedDistance(maxNodes: 40);
        $uncapped = new AptedDistance(maxNodes: PHP_INT_MAX);
        $checked  = 0;
        foreach ([6, 13, 24, 40] as $size) {
            foreach ([0.0, 0.3, 0.5, 0.85] as $threshold) {
                $a = $this->programOf($size);
                $b = $this->variantOf($size);
                $this->assertSame(
                    $uncapped->similarity($a, $b, $threshold),
                    $capped->similarity($a, $b, $threshold),
                    "in-cap pair (size {$size}, threshold {$threshold}) must be untouched",
                );
                $checked++;
            }
        }
        $this->assertSame(16, $checked);
        $this->assertSame(0, $capped->diagnostics()['gate'], 'no in-cap pair touched the ceiling');
        $this->assertSame(0, $uncapped->diagnostics()['gate']);
    }

    public function testSeamDefaultIsTheProductionCeilingOnRealShapes(): void
    {
        // The seam must not smuggle a behaviour difference at default:
        // a small real-ish pair scores the same on bare construction
        // and on an explicitly-MAX_NODES construction.
        [$a, $b] = $this->buildNearIdenticalPair(5);
        $bare  = (new AptedDistance())->similarity($a, $b, 0.85);
        $pinned = (new AptedDistance(maxNodes: AptedDistance::MAX_NODES))->similarity($a, $b, 0.85);
        $this->assertSame($pinned, $bare);
        $this->assertGreaterThan(0.85, $bare, 'builder sanity: small near-identical pair scores');
    }

    // ------------------------------------------------------------------
    // (f) Construction guard
    // ------------------------------------------------------------------

    /** @return array<string, array{0:int}> */
    public static function invalidCeilings(): array
    {
        return ['zero' => [0], 'negative' => [-5]];
    }

    /** @dataProvider invalidCeilings */
    public function testNonPositiveCeilingIsRefusedAtConstruction(int $maxNodes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('>= 1');
        new AptedDistance(maxNodes: $maxNodes);
    }
}
