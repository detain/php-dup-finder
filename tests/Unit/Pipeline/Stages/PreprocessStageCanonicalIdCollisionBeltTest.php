<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Pipeline\Stages;

use PhpParser\Node;
use PHPUnit\Framework\TestCase;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Normalization\Normalizer;
use Phpdup\Parsing\AstParser;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Util\LineRange;
use ReflectionMethod;

/**
 * once-S40 (once-064 / DET-03) — the canonical block-id collision belt.
 *
 * PreprocessStage::assignCanonicalIds() is the documented determinism
 * boundary: eight-key canonical sort, then rank-within-hash8-prefix ids.
 * The finding: within a FULL eight-key tie family — file, range start/end,
 * kind, namespace, class, name and structuralHash all equal, i.e. a
 * genuine redeclaration effectively unreachable from valid sources — the
 * stable usort keeps ARRIVAL order, and Clusterer::pickMedoid breaks its
 * final tie on first-in-list, so the boundary must never hand two members
 * the same label and the emitted medoid id must not ride which physical
 * sibling the tie landed on. Hardening (one-line uid suffix): every
 * minted id byte is registered at the emit site; a rank that would repeat
 * takes a canonical-order '_u' suffix. The prefix-keyed rank counter
 * already separates a full tie family positionally (p_0, p_1, ...), so
 * the guard is inert on every reachable input today — historic bytes
 * everywhere (EndToEndTest grammar, the goldens), structural
 * distinctness for ANY input.
 *
 * Arms: (1) ACCEPTANCE — a real redeclaration through the production
 * extractor mints DISTINCT positional ids, arrival-invariant; (2) the
 * shipped shared-counter semantics across two distinct families colliding
 * on one hash8 prefix (duplicate bodies in sibling classes — fully
 * reachable), pinned honestly; (3) triple-tie synthetic pin; (4)
 * non-colliding corpora keep legacy bytes (zero golden movement at the
 * mint layer); (5) source-grep — the uid guard stays live inside the
 * boundary: deleting it turns this belt red, the "defends" half of the
 * acceptance clause.
 */
final class PreprocessStageCanonicalIdCollisionBeltTest extends TestCase
{
    /** Seeds whose shuffle() verifiably flips the leading pair (same
     *  adversarial seam as PreprocessStageIdDeterminismTest). */
    private const FLIP_SEEDS = [0, 2, 3, 4, 42, 123];

    /** The id grammar every reachable input must keep (EndToEndTest:84 twin). */
    private const LEGACY_ID_FORMAT = '/^[0-9a-f]{8}_\d+$/';

    /** @return list<Block> */
    private function extract(string $file, string $src): array
    {
        $stmts = (new AstParser())->parseCode($src);
        $this->assertNotNull($stmts);
        $extractor  = new BlockExtractor(minSize: 1, maxSize: 100000);
        $normalizer = new Normalizer('aggressive');
        $hasher     = new SubtreeHasher();
        $out = [];
        foreach ($extractor->extract($file, $stmts) as $b) {
            $normalizer->normalize($b);
            $b->structuralHash = $hasher->hash($b->canonical);
            $out[] = $b;
        }
        return $out;
    }

    /** @param list<Block> $blocks @return list<Block> */
    private function assign(array $blocks): array
    {
        $m = new ReflectionMethod(PreprocessStage::class, 'assignCanonicalIds');
        /** @var list<Block> $out */
        $out = $m->invoke(null, $blocks);
        return $out;
    }

    /** The exact eight-key tuple the comparator orders by. */
    private function eightKeyTuple(Block $b): string
    {
        return (string) json_encode([
            $b->file, $b->range->start, $b->range->end, $b->kind,
            $b->namespace, $b->class, $b->name, $b->structuralHash,
        ]);
    }

    /**
     * @param string $hash   full structuralHash (64 hex chars)
     * @param list<int> $lines one block per line value — a REPEATED line
     *                         value duplicates the whole tuple (range is a
     *                         key), i.e. constructs a full-tie family
     */
    private function synth(string $file, string $kind, ?string $class, string $hash, int ...$lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $b = new Block(
                file: $file,
                range: new LineRange($line, $line),
                kind: $kind,
                namespace: null,
                class: $class,
                name: 'go',
                ast: new Node\Stmt\Return_(new Node\Scalar\Int_(1)),
            );
            $b->structuralHash = $hash;
            $out[] = $b;
        }
        return $out;
    }

    /**
     * ACCEPTANCE ARM: a genuine full redeclaration (every one of the eight
     * keys equal — the boundary's tie case, unreachable in practice from
     * valid sources, produced here through the real extractor) mints
     * DISTINCT ids, and the family labels stay positional under the
     * adversarial arrival seam: no tie-break can exceed the boundary.
     */
    public function testFullRedeclarationCollisionMintsDistinctIds(): void
    {
        $blocks = $this->extract(
            'Redeclare.php',
            "<?php\nclass R { function m(\$x) { return 1; } function m(\$x) { return 1; } }\n",
        );
        $methods = array_values(array_filter($blocks, static fn (Block $b): bool => $b->kind === 'method'));
        $this->assertCount(2, $methods, 'duplicate declaration must extract both methods');
        [$m1, $m2] = $methods;

        // Premise, non-vacuous: this really IS the eight-key tie the
        // docblock boundary speaks of (file/range/kind/ns/class/name/hash
        // all equal — unreachable in practice from valid PHP sources).
        $this->assertSame(
            $this->eightKeyTuple($m1),
            $this->eightKeyTuple($m2),
            'craft premise: all eight keys must tie or the pin is vacuous',
        );

        $canonical = $this->assign($methods);
        $ids = [$canonical[0]->id, $canonical[1]->id];

        // Distinct ids in the historic grammar: one family under its
        // prefix, positional ranks, no uid suffix (the once-064 emit
        // guard is structural defense, not a relabeling).
        $this->assertNotSame($ids[0], $ids[1], 'collision boundary must never mint one id twice');
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression(self::LEGACY_ID_FORMAT, $id);
            $this->assertStringNotContainsString('_u', $id);
        }
        $this->assertSame(substr($m1->structuralHash, 0, 8) . '_0', $ids[0]);
        $this->assertSame(substr($m1->structuralHash, 0, 8) . '_1', $ids[1]);

        // Positional-label invariance under arrival scramble (members[]
        // fields are byte-equal here by tie definition, so every emitted
        // byte — and the medoidId pickMedoid would emit — is fixed at the
        // mint layer regardless of run-shape).
        foreach (self::FLIP_SEEDS as $seed) {
            $shuffled = $methods;
            mt_srand($seed);
            shuffle($shuffled);
            $after = $this->assign($shuffled);
            $this->assertSame($ids, [$after[0]->id, $after[1]->id], "seed $seed must not move family labels");
        }
    }

    /**
     * Shipped shared-counter semantics, pinned honestly: two DISTINCT
     * eight-key families colliding on one hash8 prefix — identical bodies
     * in sibling classes, fully reachable (the determinism belt's arm-1
     * shape) — share ONE rank sequence in canonical order. Every id stays
     * distinct and legacy-grammatical; the uid suffix fires only if the
     * rank counter itself regressed (next arm's guard, source-pinned by
     * the last arm).
     */
    public function testPrefixCollisionFamiliesShareOneRankSequence(): void
    {
        $hash = str_repeat('d', 64);
        $blocks = array_merge(
            $this->synth('x.php', 'method', 'K1', $hash, 1, 1), // family 1, two tied members
            $this->synth('x.php', 'method', 'K2', $hash, 1, 1), // family 2, same hash8, next in the sequence
        );

        $expected = ['dddddddd_0', 'dddddddd_1', 'dddddddd_2', 'dddddddd_3'];
        $canonical = $this->assign($blocks);
        $this->assertSame(
            $expected,
            array_map(static fn (Block $b): string => $b->id, $canonical),
            'canonical K1,K1,K2 order shares one prefix counter; ids distinct, all legacy bytes',
        );
        foreach ($canonical as $b) {
            $this->assertMatchesRegularExpression(self::LEGACY_ID_FORMAT, $b->id);
            $this->assertStringNotContainsString('_u', $b->id);
        }

        // The shared sequence is canonical (content-sorted), never
        // arrival-ordered: under every flip seed the projection is
        // byte-equal, so pickMedoid's first-in-list tie can only ever
        // emit the same positional label.
        foreach (self::FLIP_SEEDS as $seed) {
            $shuffled = $blocks;
            mt_srand($seed);
            shuffle($shuffled);
            $after = $this->assign($shuffled);
            $this->assertSame(
                $expected,
                array_map(static fn (Block $b): string => $b->id, $after),
                "seed $seed: canonical order fixes the sequence, arrival cannot",
            );
        }
    }

    /**
     * Synthetic sibling of the acceptance arm: a triple full tie (same
     * tuple three times — the redeclaration case without needing three
     * physical declarations) mints three distinct positional bytes;
     * combined with the emit guard the boundary is distinct for ANY
     * multiplicity by construction.
     */
    public function testTripleTieMintsDistinctPositionalBytes(): void
    {
        $canonical = $this->assign(
            $this->synth('t.php', 'method', 'T', str_repeat('9', 64), 7, 7, 7),
        );
        $ids = array_map(static fn (Block $b): string => $b->id, $canonical);
        $this->assertSame(['99999999_0', '99999999_1', '99999999_2'], $ids);
        $this->assertCount(3, array_unique($ids), 'boundary must never mint one id twice');
    }

    /** Non-colliding corpora — every shipped golden/E2E input today —
     *  keep the exact historic bytes: no uid suffix ever appears
     *  (zero golden movement asserted at the mint layer). */
    public function testNonCollidingFamiliesMintLegacyBytes(): void
    {
        $blocks = array_merge(
            $this->synth('a.php', 'method', 'A', str_repeat('1', 64), 1, 1),
            $this->synth('b.php', 'method', 'B', str_repeat('2', 64), 1, 1),
        );
        $canonical = $this->assign($blocks);
        $this->assertSame(
            ['11111111_0', '11111111_1', '22222222_0', '22222222_1'],
            array_map(static fn (Block $b): string => $b->id, $canonical),
        );
        foreach ($canonical as $b) {
            $this->assertMatchesRegularExpression(self::LEGACY_ID_FORMAT, $b->id);
            $this->assertStringNotContainsString('_u', $b->id);
        }
    }

    /**
     * The "defends" half of the acceptance clause: the once-064 emit
     * guard must stay live inside the mint boundary. Deleting or routing
     * around the uid-suffix line turns this arm red long before any
     * consumer could observe a duplicated id in the field.
     */
    public function testEmitGuardStaysLiveInsideTheMintBoundary(): void
    {
        $src = file_get_contents(__DIR__ . '/../../../../src/Pipeline/Stages/PreprocessStage.php');
        $this->assertIsString($src);
        $start = strpos($src, 'private static function assignCanonicalIds');
        $this->assertIsInt($start, 'assignCanonicalIds() must exist at the documented boundary');
        $body = substr($src, $start);
        $end = strpos($body, "\n    }\n");
        $this->assertIsInt($end, 'method body must close');
        $body = substr($body, 0, $end);

        $this->assertStringContainsString('once-064', $body, 'boundary must stay attributed');
        $this->assertStringContainsString('isset($mintedIds[$ranked])', $body, 'uid emit guard must stay live');
        $this->assertStringContainsString("'_u'", $body, 'canonical-order suffix marker must stay live');
        $this->assertStringContainsString('$mintedIds[$b->id] = true', $body, 'every minted byte must be registered');
    }
}
