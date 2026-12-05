<?php
declare(strict_types=1);

namespace Phpdup\Tests\Unit\Extraction;

use PhpParser\Node;
use PhpParser\NodeFinder;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockAstLoader;
use Phpdup\Parsing\AstCache;
use Phpdup\Parsing\AstParser;
use Phpdup\Normalization\Normalizer;
use Phpdup\Normalization\DbOpRegistry;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Clustering\Cluster;
use Phpdup\Cli\Config;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Expr\BinaryOp\Greater;
use PhpParser\PrettyPrinter\Standard;
use Phpdup\Util\LineRange;
use Phpdup\Pipeline\PipelineState;
use Phpdup\Pipeline\Stages\ScanningStage;
use Phpdup\Pipeline\Stages\PreprocessStage;
use Phpdup\Pipeline\Stages\ClusterStage;
use Phpdup\Pipeline\Stages\RefactorStage;
use Phpdup\Pipeline\Stages\ReportStage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Relocation pins for the lazy-AST loader (fix round, review item [M]-1).
 *
 * The warm cluster cache replays member blocks with the line ranges they
 * had when the cache was written; a comment-only edit above those members
 * keeps every structuralHash (so the cache hit is correct by design) while
 * silently moving the real lines. resolve() must re-anchor from content —
 * kind + name + scope first, then an ORDER-PRESERVING claim ledger per
 * (file, kind, name, namespace, class) group — refreshing the block's
 * range, or failing loud with kind + stale hint in the message. Silence
 * is only ever acceptable when every member landed on its own node;
 * deletion-direction drift is intentionally loud (round-2 review [M-1]).
 */
final class BlockAstLoaderTest extends TestCase
{
    private string $dir;

    private AstParser $parser;

    protected function setUp(): void
    {
        $this->dir    = sys_get_temp_dir() . '/bal-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o775, true);
        $this->parser = new AstParser();
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->dir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function testStrictHitResolvesAnUnloadedBlockWithFreshRanges(): void
    {
        $file  = $this->write('a.php', self::oneFunction());
        $block = $this->functionBlock($file, 'measure_alpha');

        $loader = $this->loader();
        $block->unloadAst();
        $node = $loader->resolve($block);

        self::assertInstanceOf(Node\Stmt\Function_::class, $node);
        self::assertSame('measure_alpha', (string) $node->name, 'strict path must land on the same function');
    }

    public function testCommentDriftAboveABlockReanchorsAndRefreshesItsRange(): void
    {
        $src   = self::oneFunction();
        $file  = $this->write('b.php', $src);
        $block = $this->functionBlock($file, 'measure_alpha');
        $oldStart = $block->range->start;

        // Two lines inserted ABOVE the function; nothing inside moves
        // relative to itself — this is exactly the cluster-cache replay
        // hazard: the stale hint is now wrong by +2.
        $this->insertAfterOpen($file, 2);
        $block->unloadAst();

        $loader = $this->loader();
        $node   = $loader->resolve($block);

        self::assertInstanceOf(Node\Stmt\Function_::class, $node);
        self::assertSame($oldStart + 2, $block->range->start, 'relocated range must be refreshed');
        self::assertSame($node->getStartLine(), $block->range->start);
        self::assertSame($node->getEndLine(), $block->range->end);
        self::assertSame($block->ast, $node, 'resolve() must attach the located node');
    }

    public function testMirrorCandidatesTieBreakTowardTheInsertionSide(): void
    {
        // Two 3-line if blocks inside the same class scope, separated by a
        // blank line. After inserting two lines above the second one, the
        // stale hint for the SECOND if sits exactly equidistant between the
        // (now-unchanged) first if and the (shifted) second. The
        // insertion-bias lever must pick the candidate at-or-below the
        // hint — a pure insert above a block shifts it DOWN, never up.
        $file = $this->write('c.php', self::twoTwinIfs());
        [$first, $hint] = $this->ifBlocks($file);

        // Sanity: the two 3-line ifs are separated by one blank line.
        self::assertSame($first->range->end + 2, $hint->range->start);
        self::assertSame($hint->range->end - $hint->range->start, $first->range->end - $first->range->start);

        $this->insertAfterOpen($file, 2);
        $hint->unloadAst();

        $this->loader()->resolve($hint);

        // Re-derive truth from the edited file: the second if is now +2.
        $moved = $this->ifRanges($file);
        self::assertCount(2, $moved);
        self::assertSame($moved[1], [$hint->range->start, $hint->range->end],
            'the equidistant mirror above must lose to the true (downward-shifted) block');
    }

    public function testScopeFilterBeatsACloserSameKindBlockInAnotherClass(): void
    {
        $file  = $this->write('d.php', self::splitScopeIfs());
        $block = $this->ifBlockIn($file, 'Upper', 1);

        // Insert 10 lines near the top: Upper's if moves +10; the
        // decoy if in Lower was already closer to the stale hint and
        // moves too — scope must decide, not distance.
        $this->insertAfterOpen($file, 10);
        $block->unloadAst();

        $this->loader()->resolve($block);

        self::assertSame('Upper', $block->class);
        $ranges = $this->ifRanges($file, classFilter: 'Upper');
        self::assertSame($ranges[0], [$block->range->start, $block->range->end],
            'relocation must land inside the block\'s own class scope');
    }

    /**
     * Review round-2 [M-1] Vector 1: deleting comment lines above TWO
     * same-group members shifts both up; the pure nearest-with-bias
     * scorer hands the LOWER node to the UPPER member (distance term),
     * pre-fix double-anchored both and dropped the true block with
     * RC=0. Post-fix the second member's order window is exhausted and
     * the run dies LOUD; the hint-descending order resolves honestly.
     * Silent mis-pairing must never be observable.
     */
    public function testDeletionDriftOverTwinMembersNeverSilentlyMisAnchors(): void
    {
        $file = $this->write('f.php', self::twinIfsWithTopFillers());
        $probe = $this->freshIfPair($file);
        self::assertSame([23, 25], [$probe[0]->range->start, $probe[0]->range->end]);
        self::assertSame([30, 32], [$probe[1]->range->start, $probe[1]->range->end]);

        $this->deleteFileLines($file, 8, 15); // 15 comment lines vanish above both
        // Truth after deletion: [8,10] and [15,17].

        // File order (upper member first — what the cluster member list
        // actually is): the upper member pulls the lower node; the lower
        // member must then fail LOUD instead of double-anchoring.
        $loud = null;
        $pair = $this->freshIfPair($file, [[23, 25], [30, 32]]);
        try {
            $loader = $this->loader();
            $loader->resolve($pair[0]);
            $loader->resolve($pair[1]);
        } catch (\RuntimeException $e) {
            $loud = $e->getMessage();
        }
        if ($loud !== null) {
            self::assertStringContainsString('could not relocate', $loud);
            self::assertStringContainsString('kind if', $loud);
        } else {
            // The only permitted silent completion is the honest pairing.
            self::assertSame([8, 10], [$pair[0]->range->start, $pair[0]->range->end]);
            self::assertSame([15, 17], [$pair[1]->range->start, $pair[1]->range->end]);
        }

        // Hint-descending order: monotone constraints land both members
        // on their true nodes — deletions are loud OR correct.
        $loader = $this->loader();
        $pair = $this->freshIfPair($file, [[23, 25], [30, 32]]);
        $loader->resolve($pair[1]);
        $loader->resolve($pair[0]);
        self::assertSame([8, 10], [$pair[0]->range->start, $pair[0]->range->end]);
        self::assertSame([15, 17], [$pair[1]->range->start, $pair[1]->range->end]);
    }

    /**
     * Review round-2 [M-1] Vector 2: an 8-line comment deletion moves
     * sibling B from [24,26] EXACTLY onto stale member A's hint [16,18].
     * Pre-fix, findStrict served B's node to A with zero uniqueness
     * checks and A's truth [8,10] vanished silently. Post-fix either the
     * steal is refused (B first ⇒ both correct) or the robbed member
     * starves loudly (A first ⇒ B dies on an exhausted window).
     */
    public function testSiblingDriftingOntoAStaleHintIsLoudOrCorrectNeverSilent(): void
    {
        $file = $this->write('g.php', self::vector2Geometry());
        $probe = $this->freshIfPair($file);
        self::assertSame([16, 18], [$probe[0]->range->start, $probe[0]->range->end]);
        self::assertSame([24, 26], [$probe[1]->range->start, $probe[1]->range->end]);

        $this->deleteFileLines($file, 8, 8); // A -> [8,10]; B -> [16,18] exactly A's stale hint

        // B first: it re-anchors honestly to [16,18]; then A's strict hit
        // on that foreign-CLAIMED span must be refused and A must land
        // on its true [8,10].
        $loader = $this->loader();
        [$a, $b] = $this->freshIfPair($file, [[16, 18], [24, 26]]);
        $loader->resolve($b);
        $loader->resolve($a);
        self::assertSame([16, 18], [$b->range->start, $b->range->end]);
        self::assertSame([8, 10], [$a->range->start, $a->range->end],
            'a strict hit already claimed by another member must not be served twice');

        // Fresh state, A first: A momentarily takes [16,18] (its hint),
        // but B's window then exhausts — loud death, never a silent
        // both-anchored report.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not relocate/');
        $loader2 = $this->loader();
        [$a2, $b2] = $this->freshIfPair($file, [[16, 18], [24, 26]]);
        $loader2->resolve($a2);
        $loader2->resolve($b2);
    }

    public function testThirdMemberWithNoLiveCounterpartFailsLoud(): void
    {
        // Count law: two stale hints anchor (unchanged file, strict
        // path), a third stale hint from an older cache has no node
        // left to claim — loud, not a re-serve of an anchored span.
        $file   = $this->write('h.php', self::twoTwinIfs());
        [$u, $l] = $this->ifBlocks($file);
        $loader = $this->loader();
        $u->unloadAst();
        $l->unloadAst();
        $loader->resolve($u);
        $loader->resolve($l);

        [$ul, $ll] = $this->ifBlocks($file);
        $ghost = new Block($file, $ll->range, 'if', 'TwinLand', 'TwinHost', null, $ul->ast ?? new Node\Stmt\Nop());
        $ghost->unloadAst();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not relocate/');
        $loader->resolve($ghost);
    }

    public function testAnonymousClassMembersReanchorLikeNamedOnes(): void
    {
        // Regression pin for the sentinel bug the src/ self-scan warm
        // replay caught: BlockVisitor marks anonymous classes as
        // '<anonymous>' (BlockExtractor.php:101) and stores exactly that
        // in Block::$class — the loader's scope filter must use the same
        // literal. A divergent sentinel silently drops every
        // anonymous-class candidate, turning an honest insertion drift
        // into a loud 'could not relocate' on real code (the loader's own
        // visitors' guard clauses in this very file).
        $file  = $this->write('g.php', self::anonymousTwinIfs());
        $pairs = $this->anonymousIfBlocks($file);
        self::assertCount(2, $pairs);

        $before = array_map(static fn (Block $b): array => [$b->range->start, $b->range->end], $pairs);

        $this->insertAfterOpen($file, 2);
        foreach ($pairs as $p) {
            $p->unloadAst();
        }

        $loader = $this->loader();
        $loader->resolve($pairs[0]);
        $loader->resolve($pairs[1]);

        $live = $this->ifRanges($file);
        self::assertSame($live, [
            [$pairs[0]->range->start, $pairs[0]->range->end],
            [$pairs[1]->range->start, $pairs[1]->range->end],
        ], 'pure +2 insertion drift inside anonymous scope must re-anchor honestly, in file order');
        self::assertSame([$before[0][0] + 2, $before[0][1] + 2], $live[0]);
    }

    public function testDeletedBlockStillFailsLoudWithKindAndHintedRange(): void
    {
        $file  = $this->write('e.php', self::oneFunction());
        $block = $this->functionBlock($file, 'measure_alpha');
        $hint  = (string) $block->range;

        // Content removal: no candidate at any distance — loud throw.
        file_put_contents($file, "<?php\n// the function is gone\n");
        $block->unloadAst();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches(
            '/could not relocate block .* \(kind function, hinted range ' . preg_quote($hint, '/') . '\)/'
        );
        $this->loader()->resolve($block);
    }

    // ------------------------------------------- round-4 content binding

    /**
     * Review round-3 [M-1]: with a threaded Config, re-anchoring is
     * CONTENT-BOUND — a candidate may only serve a member whose stored
     * structuralHash it reproduces through the same normalization
     * pipeline. Same-kind decoys (sub-threshold echo-ifs that were never
     * cluster members) can no longer win on positional score at all.
     */
    public function testDistinctContentTwinsAnchorOrderFree(): void
    {
        // The crown property: members with MUTUALLY DISTINCT content each
        // have exactly one live twin, so every stale hint re-anchors to
        // ITS OWN node in every resolution order. r3's deletion-drift
        // forward leg died loud here (the upper member greedily took the
        // lower node); under content binding that greed cannot happen.
        $file = $this->write('r4a.php', self::distinctContentTwins());
        $pair = $this->ifPairBlocks($file, unload: false); // [23,25] + [30,32], bodies +=1 / min()
        $this->mintHashes($file, $pair[0], $pair[1]);
        $pair[0]->unloadAst();
        $pair[1]->unloadAst();
        self::assertNotSame('', $pair[0]->structuralHash);
        self::assertNotSame($pair[0]->structuralHash, $pair[1]->structuralHash,
            'the fixtures\' twins are deliberately different content');

        $this->deleteFileLines($file, 8, 15);       // truths [8,10] + [15,17]

        foreach (['forward', 'reverse'] as $label) {
            [$m1, $m2] = $this->ifPairBlocks($file, [[23, 25], [30, 32]], unload: false);
            $this->mintHashes($file, $m1, $m2);
            $m1->unloadAst();
            $m2->unloadAst();
            $loader = $this->loaderWithConfig($file);
            if ($label === 'reverse') {
                $loader->resolve($m2);
                $loader->resolve($m1);
            } else {
                $loader->resolve($m1);              // forward — r3 was LOUD here
                $loader->resolve($m2);
            }
            self::assertSame([8, 10], [$m1->range->start, $m1->range->end], "$label leg: m1 own twin");
            self::assertSame([15, 17], [$m2->range->start, $m2->range->end], "$label leg: m2 own twin");
        }
    }

    public function testDecoyPoolNeverServesStrangersToMembers(): void
    {
        // Reviewer fork5 shape: two 4-line list-assign members with
        // IDENTICAL content (one class) and 4-line echo decoys wedged
        // between them — the decoys score nearer to the stale hints than
        // either twin and won silently under r3\'s positional law.
        $file = $this->write('r4b.php', self::decoyGeometry());
        $probe = $this->decoyMembers($file);        // live [16,19] + [24,27]
        $this->mintHashes($file, $probe[0], $probe[1]);
        self::assertSame($probe[0]->structuralHash, $probe[1]->structuralHash);
        self::assertSame([[16, 19], [20, 23], [24, 27], [28, 31]], $this->ifRanges($file),
            'fixture geometry sanity: m1, d1, m2, d2');

        $this->deleteFileLines($file, 6, 10);       // truths m1 [6,9] m2 [14,17]

        // Forward per-block order: the upper hint\'s nearest twin is
        // m2\'s physical node; the lower member must then either pair
        // honestly or starve LOUD. What may NEVER happen is a decoy span
        // ([10,13]/[18,21]) landing in a member.
        [$m1, $m2] = $this->decoyMembers($file, [[16, 19], [24, 27]]);
        $this->mintHashes($file, $m1, $m2);
        $m1->unloadAst();
        $m2->unloadAst();
        $loud = null;
        try {
            $loader = $this->loaderWithConfig($file);
            $loader->resolve($m1);
            $loader->resolve($m2);
        } catch (\RuntimeException $e) {
            $loud = $e->getMessage();
        }
        if ($loud !== null) {
            self::assertStringContainsString('could not relocate', $loud);
            self::assertStringContainsString('kind if', $loud);
        }
        foreach ([[$m1->range->start, $m1->range->end], [$m2->range->start, $m2->range->end]] as $s) {
            self::assertNotSame([10, 13], $s, 'decoy d1 must never be served into a member slot');
            self::assertNotSame([18, 21], $s, 'decoy d2 must never be served into a member slot');
        }

        // Hint-descending order lands the honest pairing (monotone window
        // + content twins): loud-or-correct holds at this strength.
        [$n1, $n2] = $this->decoyMembers($file, [[16, 19], [24, 27]]);
        $this->mintHashes($file, $n1, $n2);
        $n1->unloadAst();
        $n2->unloadAst();
        $loader = $this->loaderWithConfig($file);
        $loader->resolve($n2);
        $loader->resolve($n1);
        self::assertSame([14, 17], [$n2->range->start, $n2->range->end]);
        self::assertSame([6, 9], [$n1->range->start, $n1->range->end]);
    }

    public function testUniqueContentTwinAnchorsEvenWhenStrangersScoreBetter(): void
    {
        // POSITIVE CONTROL [M-1]: a lone member whose stale hint scores a
        // same-span decoy strictly better than its content twin (distance
        // 4 vs 4, insertion bias on the decoy) — content binding must
        // still land it on a twin, never on the decoy.
        $file = $this->write('r4c.php', self::decoyGeometry());
        $probe = $this->decoyMembers($file);
        $this->mintHashes($file, $probe[0], $probe[1]);

        $this->deleteFileLines($file, 6, 10);       // truths [6,9] + [14,17]

        [$member] = $this->decoyMembers($file, [[16, 19]]);
        $this->mintHashes($file, $member);
        $member->unloadAst();
        $this->loaderWithConfig($file)->resolve($member);
        self::assertSame([14, 17], [$member->range->start, $member->range->end],
            'nearest content twin wins over the nearer-scored decoy');

        // And the pure-stranger door: a hint whose content has been
        // deleted outright starves loudly.
        file_put_contents($file, "<?php\nnamespace F1Land;\nfunction gone(int \$x): int {\n    return \$x;\n}\n");
        [$ghost] = $this->decoyMembersFreshNoParse($file, [[16, 19]]);
        $ghost->structuralHash = $probe[0]->structuralHash;
        $ghost->unloadAst();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not relocate/');
        $this->loaderWithConfig($file)->resolve($ghost);
    }

    /**
     * Vector-2 geometry with REAL hashes: an 8-line comment deletion
     * moves the different-content sibling exactly onto the stale hint.
     * r3 refused the steal only via claim bookkeeping (order-dependent);
     * the strict-side content gate refuses it unconditionally, so BOTH
     * member orders now anchor correctly and quietly.
     */
    public function testImposterOnStaleHintRefusedByStrictContentGate(): void
    {
        $file = $this->write('r4d.php', self::imposterGeometry());
        $pair = $this->ifPairBlocks($file, unload: false); // A [16,18] +=1, B [24,26] min()
        $this->mintHashes($file, $pair[0], $pair[1]);
        self::assertNotSame($pair[0]->structuralHash, $pair[1]->structuralHash);

        $this->deleteFileLines($file, 8, 8);        // A truth [8,10]; B lands on [16,18]

        foreach ([[0, 1], [1, 0]] as $label => $swap) {
            [$a, $b] = $this->ifPairBlocks($file, [[16, 18], [24, 26]], unload: false);
            $this->mintHashes($file, $a, $b);
            $a->unloadAst();
            $b->unloadAst();
            $loader = $this->loaderWithConfig($file);
            if ($swap) {
                $loader->resolve($b);
                $loader->resolve($a);
            } else {
                $loader->resolve($a);               // r3: this order stayed loud
                $loader->resolve($b);
            }
            self::assertSame([8, 10], [$a->range->start, $a->range->end], "A-first leg $label");
            self::assertSame([16, 18], [$b->range->start, $b->range->end], "B leg $label");
        }
    }

    // -------------------------------------------------------- sweep level

    public function testRebaseSweepPairsMembersToTheirContentTwins(): void
    {
        // The batch law the per-block greedy cannot reach: two
        // identical-content members + decoys — the DP sweep pairs them to
        // the live twins in order, no matter what the greedy would have
        // done. Ranges refresh while the lazy profile holds (no ast).
        $file = $this->write('r4e.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);         // live [16,19] + [24,27]
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$m1, $m2] = $pair;
        $m1->unloadAst();
        $m2->unloadAst();

        $this->deleteFileLines($file, 6, 10);       // live truths [6,9] + [14,17]

        $cluster = new Cluster('Fdeadbeefdeadbeef', [$m1, $m2], 1.0, true);
        $this->loaderWithConfig($file)->rebaseClusters([$cluster]);

        self::assertSame([6, 9], [$m1->range->start, $m1->range->end]);
        self::assertSame([14, 17], [$m2->range->start, $m2->range->end]);
        self::assertTrue($m1->isAstUnloaded(), 'the sweep refreshes ranges only — lazy profile kept');
        self::assertTrue($m2->isAstUnloaded());
    }

    /**
     * engine-040 (half A): the escalation sweep's starve law is
     * always-skip + note, never run death. Geometry unchanged from the
     * old FailsLoud pin — three same-class members, two live content
     * twins — but the surplus tail now drops: the ghost leaves the
     * (shared) cluster by object identity, the honest prefix pairs onto
     * truth, and a relocated-degrade note names the skipped block, its
     * kind and its hinted range. The cluster mutation is visible through
     * the caller's own Cluster object because members ride the shared
     * instance (below-two clusters are inert downstream by existing
     * guards).
     */
    public function testRebaseSweepStarvedThirdMemberDegradesToLoudSkip(): void
    {
        $file = $this->write('r4f.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);
        $this->mintHashes($file, $pair[0], $pair[1]);
        $ghost = clone $pair[1];                    // third member, same class, no live twin
        foreach ([$pair[0], $pair[1], $ghost] as $b) {
            $b->unloadAst();                        // the sweep collects unloaded members only
        }

        $this->deleteFileLines($file, 6, 10);

        $cluster = new Cluster('Ffeedfacefeedface1', [$pair[0], $pair[1], $ghost], 1.0, true);
        $loader  = $this->loaderWithConfig($file);
        $loader->rebaseClusters([$cluster]);        // no throw: the run lives on

        self::assertSame([$pair[0], $pair[1]], $cluster->members, 'the starved ghost leaves the cluster by identity');
        self::assertSame([6, 9], [$pair[0]->range->start, $pair[0]->range->end], 'honest prefix still pairs onto truth');
        self::assertSame([14, 17], [$pair[1]->range->start, $pair[1]->range->end]);
        self::assertSame([24, 27], [$ghost->range->start, $ghost->range->end], 'a degraded member keeps its stale hint — it reports nothing');
        self::assertTrue($ghost->isAstUnloaded(), 'the drop never fake-resolves the ghost');

        $notes = $loader->relocationDegrades();
        self::assertCount(1, $notes, 'always-skip carries its note');
        self::assertStringContainsString('relocated-degrade', $notes[0]);
        self::assertStringContainsString('kind if', $notes[0]);
        self::assertStringContainsString('hinted range 24-27', $notes[0]);
        self::assertStringContainsString('3 stale member(s), 2 live content twin(s)', $notes[0]);

        $stats = $loader->rebaseStats();
        self::assertSame(1, $stats['degrades'], 'the degrade counter is the sweep-level evidence');
        self::assertSame(1, $stats['keys']);
        self::assertSame(0, $stats['freshKeys'], 'the starved key escalated, never booked fresh');
        self::assertGreaterThan(0, $stats['hashes'], 'the content law was honestly paid before the skip');
    }

    /**
     * The total-loss leg of the degrade law: a class whose live bodies
     * are ALL gone starves every member — the cluster drains to empty
     * (its <2 arms are inert downstream) and each drop is separately
     * noted. Nothing throws; nothing is guessed.
     */
    public function testEscalationDegradesEntireClassWhenNoTwinLives(): void
    {
        $file = $this->write('r4g.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);         // live [16,19] + [24,27]
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$m1, $m2] = $pair;
        $m1->unloadAst();
        $m2->unloadAst();

        // Both twin bodies vanish; the same-scope echo decoys survive.
        file_put_contents($file, "<?php\n\nnamespace F1Land;\n\nfunction twin_gate(int \$x): int {\n"
            . "    if (\$x > 5) {\n        echo 'd1';\n        \$junk = 1;\n    }\n"
            . "    if (\$x > 6) {\n        echo 'd2';\n        \$junk = 2;\n    }\n"
            . "    return \$x;\n}\n");

        $cluster = new Cluster('Fdeadbeef0000de1', [$m1, $m2], 1.0, true);
        $loader  = $this->loaderWithConfig($file);
        $loader->rebaseClusters([$cluster]);        // empty live corpus ⇒ full escalation

        self::assertSame([], $cluster->members, 'zero live twins ⇒ the whole class degrades');
        $notes = $loader->relocationDegrades();
        self::assertCount(2, $notes);
        self::assertStringContainsString('hinted range 16-19', $notes[0]);
        self::assertStringContainsString('hinted range 24-27', $notes[1]);
        self::assertStringContainsString('2 stale member(s), 0 live content twin(s)', $notes[0]);
        self::assertSame(2, $loader->rebaseStats()['degrades']);
        self::assertSame(1, $loader->rebaseStats()['keys'], 'one key swept, once');
    }

    /**
     * once-S07 (finding once-023): the relocated-degrade seam has a real
     * consumer OUTSIDE the defining class. Warm-replay geometry (stale
     * hints, one starved ghost member) driven through the RUN layer:
     * RefactorStage's sweep skips the ghost with a note, and the note now
     * rides $state->scanNotes — the once-S37 carrier ReportStage threads
     * into the report payload (summary.scan_notes). Before this row the
     * note died in-process and the degraded member vanished silently from
     * the --apply surface. A cold (fresh-scan) run never arms the sweep
     * and never rides the seam — the zero-move posture holds.
     */
    public function testStageSeamSurfacesDegradeNoteThroughScanNotesCarrier(): void
    {
        $file = $this->write('s07-drain.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);
        $this->mintHashes($file, $pair[0], $pair[1]);
        $ghost = clone $pair[1];                    // third member, no live twin
        foreach ([$pair[0], $pair[1], $ghost] as $b) {
            $b->unloadAst();
        }
        $this->deleteFileLines($file, 6, 10);       // live truths [6,9] + [14,17]

        $cluster = new Cluster('Fs07drain0000001', [$pair[0], $pair[1], $ghost], 1.0, true);

        $state = new PipelineState(Config::defaults([$file]));
        $state->files = [$file];
        $state->clusters = [$cluster];
        $state->clustersReplayed = true;            // warm replay keeps the sweep armed

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        self::assertSame([$pair[0], $pair[1]], $cluster->members, 'the ghost degraded before the stage ran on');
        $notes = array_values(array_filter(
            $state->scanNotes,
            static fn (string $n): bool => str_contains($n, 'relocated-degrade'),
        ));
        self::assertCount(1, $notes, 'the sweep note rides the run scan-notes carrier');
        self::assertStringContainsString('hinted range 24-27', $notes[0]);

        // Same carrier leg the scanner notes ride (once-S37 / the seam
        // pinned at FileScannerTest::testS37Fix1WiredCarriersReachReportLayer):
        // ReportStage threads state->scanNotes unchanged into the payload.
        (new ReportStage(limit: 50, showStats: false))->run($state, new NullOutput());
        self::assertNotNull($state->report);
        $payload = array_values(array_filter(
            $state->report->scanNotes,
            static fn (string $n): bool => str_contains($n, 'relocated-degrade'),
        ));
        self::assertSame($notes, $payload, 'the degrade note reaches the report on the same carrier');
    }

    /** once-S07 zero-move pin: a cold run never drains anything onto the carrier. */
    public function testFreshScanStageRunAddsNoCarrierNotes(): void
    {
        $file = $this->write('s07-cold.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);
        $this->mintHashes($file, $pair[0], $pair[1]);

        $cluster = new Cluster('Fs07cold00000001', $pair, 1.0, true);

        $state = new PipelineState(Config::defaults([$file]));
        $state->clusters = [$cluster];

        (new RefactorStage(useCache: false))->run($state, new NullOutput());

        self::assertSame([], $state->scanNotes, 'trustFreshScan switches the sweep (and its notes) off — the carrier stays clean');
    }

    /**
     * ROOT-CAUSE pin (engine-040 half A): the shape that killed the PERF
     * vendor run. A compact one-line
     * `if (...) { ... } else if (...) { ... } else { ... };` nests TWO
     * If_ nodes sharing ONE start==end span (nikic/php-parser
     * Parser/Php7.php:1635 — and :1787 — hosts exactly that), so the
     * finding's 'hinted range 1635-1635' is a collision span. With
     * span-equality claims the outer member's anchor SHADOWS the
     * physically distinct inner node: the inner either dies loud or —
     * with a content-twin decoy line below, as real files provide —
     * silently mis-anchors onto the decoy. Node-identity claims reach
     * past the claimed span to the inner node: both legs anchor on
     * their own line, in BOTH resolve orders, and claim-ledger re-entry
     * keeps serving the two distinct nodes.
     */
    public function testCompactOneLineIfElseifChainRelocatesBothNestedNodes(): void
    {
        $file = $this->write('s17a.php', self::compactElseIfChain());

        // The acceptance's degenerate-hint reproduction from the fixture
        // itself: two distinct if-nodes on one [18,18] span (pre-order,
        // outer first).
        $nodes = (new NodeFinder())->findInstanceOf(
            (new AstParser())->parseFile($file) ?? [],
            Node\Stmt\If_::class
        );
        $chain = array_values(array_filter(
            $nodes,
            static fn (Node $n): bool => $n->getStartLine() === 18 && $n->getEndLine() === 18
        ));
        self::assertCount(2, $chain, 'the compact chain must host outer + nested else-if on one span');
        [$outerNode, $innerNode] = $chain;

        $printer = new Standard();
        self::assertSame('$x > 1', $printer->prettyPrintExpr($outerNode->cond), 'pre-order: outer first');
        self::assertSame('$x > 2', $printer->prettyPrintExpr($innerNode->cond), 'the elseif subtree is its own node');

        foreach ([['outer-first', false], ['inner-first', true]] as [$label, $innerFirst]) {
            $ob = new Block($file, new LineRange(18, 18), 'if', 'OL1', 'CompactHost', null, $outerNode);
            $ib = new Block($file, new LineRange(18, 18), 'if', 'OL1', 'CompactHost', null, $innerNode);
            $this->mintHashes($file, $ob, $ib);
            self::assertNotSame($ob->structuralHash, $ib->structuralHash,
                'chain and elseif subtree are distinct content classes');
            $ob->unloadAst();
            $ib->unloadAst();
            $loader = $this->loaderWithConfig($file);
            if ($innerFirst) {
                $ni = $loader->resolve($ib);
                $no = $loader->resolve($ob);
            } else {
                $no = $loader->resolve($ob);
                $ni = $loader->resolve($ib);
            }
            self::assertSame([18, 18], [$ob->range->start, $ob->range->end], "$label: outer stays on its line");
            self::assertSame([18, 18], [$ib->range->start, $ib->range->end],
                "$label: pre-fix the span-shadowed inner member mis-anchored onto the content-twin decoy at line 20");
            self::assertSame('$x > 1', $printer->prettyPrintExpr($no->cond), "$label: outer attached bytes");
            self::assertSame('$x > 2', $printer->prettyPrintExpr($ni->cond), "$label: inner attached bytes");

            // Claim-ledger re-entry must keep both distinct identities.
            $ob->unloadAst();
            $ib->unloadAst();
            self::assertSame($no, $loader->resolve($ob), "$label: re-entry serves the outer node again");
            self::assertSame($ni, $loader->resolve($ib), "$label: re-entry serves the inner node again");
            self::assertSame(0, $loader->rebaseStats()['degrades'], 'resolve-path relocations are never degrades');
        }
    }

    /**
     * ROOT-CAUSE pin (engine-040 half B): the shared-member overlap a
     * warm cluster-cache replay hands the sweep. The medoid-ball split may
     * park the SAME Block instance in two clusters and the cache round-trip
     * preserves that identity. Before the dedupe law the object was listed
     * once per holding cluster: the class counted 4 members against 2 live
     * twins, the "starve" arm double-claimed both twins for the first
     * object's two listings, and dropped the second object from ONE owner
     * only — its other owner still carried the stale member, and the strict
     * resolve() backstop then killed the whole run with an uncaught
     * RuntimeException (the ProgressIndicator.php crash the vendor probe
     * reproduced). One anchor obligation per distinct object: both members
     * pair honestly, zero degrades, both clusters keep both members, and
     * resolve() from either owner serves its node.
     */
    public function testSharedMemberAcrossTwoClustersRelocatesOnceWithoutStarving(): void
    {
        $file  = $this->write('s17b-overlap.php', self::decoyGeometry());
        $pair  = $this->decoyMembers($file, [[13, 16], [21, 24]]); // stale hints, live bytes at 16-19 / 24-27
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$mA, $mB] = $pair;
        $mA->unloadAst();
        $mB->unloadAst();

        $clusterX = new Cluster('Foverlap0000000001', [$mA, $mB], 1.0, true);
        $clusterY = new Cluster('Foverlap0000000002', [$mA, $mB], 1.0, true); // SAME objects

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([$clusterX, $clusterY]);

        self::assertSame([16, 19], [$mA->range->start, $mA->range->end], 'first shared member anchors honestly');
        self::assertSame([24, 27], [$mB->range->start, $mB->range->end], 'second shared member anchors honestly');
        self::assertSame([$mA, $mB], $clusterX->members, 'owner X keeps both — no phantom starve');
        self::assertSame([$mA, $mB], $clusterY->members, 'owner Y keeps both — no phantom starve');
        self::assertSame(0, $loader->rebaseStats()['degrades'], 'the overlap is not a loss');
        self::assertSame([], $loader->relocationDegrades());
        self::assertSame(1, $loader->rebaseStats()['keys'], 'one positional key, swept once');

        // Both owners resolve() the same objects: the second listing must
        // re-enter its own claim, never re-guess (this is where the vendor
        // run died pre-fix).
        $mA->unloadAst();
        $servedA = $loader->resolve($mA);
        self::assertNotNull($servedA, 'resolve() from the shared owner serves its node');
        self::assertSame([16, 19], [$mA->range->start, $mA->range->end], 'resolve keeps the assigned truth');
        self::assertSame($servedA, $mA->ast);

        $mB->unloadAst();
        $servedB = $loader->resolve($mB);
        self::assertNotNull($servedB, 'the second shared member resolves too — no stale survivor');
        self::assertSame([24, 27], [$mB->range->start, $mB->range->end]);
        self::assertSame(0, $loader->rebaseStats()['degrades'], 'relocation via claims is never a degrade');
    }

    /**
     * The other half of the overlap law: when members GENUINELY lose their
     * bodies (zero live twins), a shared object must degrade out of every
     * owning cluster — a degraded member dropped from one owner only leaves
     * the second owner carrying an un-resolvable stale member (the exact
     * run-death the always-skip posture exists to prevent). One note per
     * starved member regardless of owner count (half-A law).
     */
    public function testStarvedSharedMemberDegradesOutOfEveryOwningCluster(): void
    {
        $file = $this->write('s17b-dualdrop.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$mA, $mB] = $pair;
        $mA->unloadAst();
        $mB->unloadAst();

        // Both twin bodies vanish; the same-scope echo decoys survive.
        file_put_contents($file, "<?php\n\nnamespace F1Land;\n\nfunction twin_gate(int \$x): int {\n"
            . "    if (\$x > 5) {\n        echo 'd1';\n        \$junk = 1;\n    }\n"
            . "    if (\$x > 6) {\n        echo 'd2';\n        \$junk = 2;\n    }\n"
            . "    return \$x;\n}\n");

        $clusterX = new Cluster('Fdualdrop000000001', [$mA, $mB], 1.0, true);
        $clusterY = new Cluster('Fdualdrop000000002', [$mA, $mB], 1.0, true); // SAME objects

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([$clusterX, $clusterY]);

        self::assertSame([], $clusterX->members, 'total loss drains owner X');
        self::assertSame([], $clusterY->members, 'total loss drains owner Y too — no stale survivor anywhere');
        $notes = $loader->relocationDegrades();
        self::assertCount(2, $notes, 'one note per starved member, not per owner edge');
        self::assertSame(2, $loader->rebaseStats()['degrades']);
        self::assertTrue($mA->isAstUnloaded() && $mB->isAstUnloaded(), 'drops never fake-resolve');
    }

    /**
     * The freshness consequence of the dedupe law: a shared member whose
     * corpus has NOT drifted must book through the [C-1] fast path like any
     * clean replay — the class multiset the proof compares against the live
     * corpus counts each physical block once on BOTH sides. Pre-dedupe the
     * same key double-counted the member side (4 listings vs 2 live spans),
     * forced a content escalation, and (with the old single-owner drop) fed
     * the stale survivor to the strict backstop. Zero paid chains here is
     * the evidence the two multisets finally agree.
     */
    public function testSharedMemberOnUndriftedCorpusBooksFreshWithoutPayingContent(): void
    {
        $file = $this->write('s17b-fresh.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);          // hints == live truth
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$mA, $mB] = $pair;
        $mA->unloadAst();
        $mB->unloadAst();
        // The run's live extraction: a second parse of the same bytes,
        // distinct objects carrying the current spans + hashes (the
        // booking evidence the [C-1] proof compares the member side with).
        $live = $this->decoyMembers($file);
        $this->mintHashes($file, $live[0], $live[1]);

        $clusterX = new Cluster('Fovfresh000000001', [$mA, $mB], 1.0, true);
        $clusterY = new Cluster('Fovfresh000000002', [$mA, $mB], 1.0, true);

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([$clusterX, $clusterY], $live);

        $stats = $loader->rebaseStats();
        self::assertSame(1, $stats['keys']);
        self::assertSame(1, $stats['freshKeys'], 'the overlapped key books fresh once deduped');
        self::assertSame(0, $stats['hashes'], 'zero content chains paid — the multiset proof is exact');
        self::assertSame(0, $stats['degrades'], 'nothing starves on an undrifted corpus');
        self::assertSame([$mA, $mB], $clusterX->members);
        self::assertSame([$mA, $mB], $clusterY->members);

        $mA->unloadAst();
        self::assertNotNull($loader->resolve($mA), 'fresh booking serves resolve() without guessing');
        self::assertSame([16, 19], [$mA->range->start, $mA->range->end]);
    }

    // ------------------------------------------------- [m-2] freshness law

    public function testFreshGroupsAreProvenWithoutAnyHashing(): void
    {
        // The fast path itself: cold-shape members (hints == live spans)
        // covering EVERY live node of the key — CLASS-SCOPED span identity
        // (the [C-1] hardening: the proof runs per hash-class against the
        // live-block corpus, geometry alone no longer books) proves zero
        // drift, so the sweep consumes no content recomputation at all,
        // and resolve() may skip the strict-side [M-1] gate on the
        // certified key without ever guessing.
        $file = $this->write('r5a.php', self::twoTwinIfs());
        $pair = $this->ifPairBlocks($file, null, false);  // loaded, live hints
        $this->mintHashes($file, $pair[0], $pair[1]);
        self::assertSame($pair[0]->structuralHash, $pair[1]->structuralHash,
            'aggressive mode folds the literals: both twins share one class');
        [$m1, $m2] = $pair;
        $s1 = [$m1->range->start, $m1->range->end];
        $s2 = [$m2->range->start, $m2->range->end];
        $m1->unloadAst();
        $m2->unloadAst();

        $loader = $this->loaderWithConfig($file);
        // The members ARE the live corpus here (same objects, ranges and
        // hashes survive unloadAst): class buckets match ⇒ book fresh.
        $loader->rebaseClusters([new Cluster('F0123456789abcde', [$m1, $m2], 1.0, true)], [$m1, $m2]);

        $stats = $loader->rebaseStats();
        self::assertSame(1, $stats['keys']);
        self::assertSame(1, $stats['freshKeys'], 'fully-clustered class-exact key must be booked fresh');
        self::assertSame(0, $stats['hashes'], 'the freshness proof must not hash a single candidate');
        self::assertSame($s1, [$m1->range->start, $m1->range->end], 'class-exact ⇒ nothing to refresh');
        self::assertSame($s2, [$m2->range->start, $m2->range->end]);

        $n1 = $loader->resolve($m1);
        $n2 = $loader->resolve($m2);
        self::assertNotNull($n1);
        self::assertNotNull($n2);
        self::assertSame($n1, $m1->ast);
        self::assertSame(0, $loader->rebaseStats()['hashes'],
            'strict hits on certified keys skip the content gate — identity, not guess');
    }

    public function testDecoyCountMismatchEscalatesWithRealHashing(): void
    {
        // Rejection side of the same proof: two members among two
        // same-scope strangers ⇒ counts disagree ⇒ the FULL content law
        // runs (and costs) — cold spans simply pass through the DP.
        $file = $this->write('r5b.php', self::decoyGeometry());
        $pair = $this->decoyMembers($file);
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$m1, $m2] = $pair;
        $m1->unloadAst();
        $m2->unloadAst();

        // The live corpus holds TWO more same-key blocks (the echo-if
        // decoys): orphan hash-classes in the live map defeat the class
        // count check even though the member hints match their own spans.
        $decoys = array_values(array_filter(
            $this->allIfBlocks($file),
            static fn (Block $b): bool => !in_array([$b->range->start, $b->range->end], [[16, 19], [24, 27]], true)
        ));
        self::assertCount(2, $decoys, 'the two decoy guards must be carriers too');
        $this->mintHashes($file, ...$decoys);

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters(
            [new Cluster('Fabcdef0123456789', [$m1, $m2], 1.0, true)],
            array_merge([$m1, $m2], $decoys)
        );

        $stats = $loader->rebaseStats();
        self::assertSame(0, $stats['freshKeys'], 'a key with decoy blocks can never be proven fresh');
        self::assertGreaterThan(0, $stats['hashes'], 'escalation must pay the content law');
        self::assertSame([16, 19], [$m1->range->start, $m1->range->end]);
        self::assertSame([24, 27], [$m2->range->start, $m2->range->end]);
    }

    public function testDriftedKeyFailsFreshnessAndAnchorsOnTruth(): void
    {
        // Drift breaks the proof even with equal counts: count-match holds
        // (two members, two live nodes) but spans disagree ⇒ escalate ⇒
        // twins pair onto the moved truth.
        $file = $this->write('r5c.php', self::twoTwinIfs());
        $pair = $this->ifPairBlocks($file, null, false);
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$m1, $m2] = $pair;
        $before = [$m1->range->start, $m2->range->start];
        $m1->unloadAst();
        $m2->unloadAst();

        $this->insertAfterOpen($file, 2); // both shift +2 — hints now stale

        // Comment-only drift preserves both hashes (normalization ignores
        // comments): the live carriers are the SAME classes at shifted
        // spans, so the per-class SPAN leg — not the class-set leg —
        // defeats booking and the full law re-anchors.
        $carriers = $this->ifPairBlocks($file, null, false);
        $this->mintHashes($file, $carriers[0], $carriers[1]);

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([new Cluster('F987654321fedcba', [$m1, $m2], 1.0, true)], $carriers);

        self::assertSame(0, $loader->rebaseStats()['freshKeys'], 'drift must defeat the proof');
        self::assertGreaterThan(0, $loader->rebaseStats()['hashes']);
        self::assertSame($before[0] + 2, $m1->range->start);
        self::assertSame($before[1] + 2, $m2->range->start);
    }

    public function testNearMissHintWithEqualCountsEscalates(): void
    {
        // A stale hint off by one line, counts intact: the pigeonhole
        // needs EVERY span exact — one near-miss escalates, and the DP
        // still lands both members on their live bodies.
        $file = $this->write('r5d.php', self::twoTwinIfs());
        $pair = $this->ifPairBlocks($file, null, false);
        $this->mintHashes($file, $pair[0], $pair[1]);
        [$m1, $m2] = $pair;
        $m1->unloadAst();
        $m2->unloadAst();

        // Capture the untouched live corpus BEFORE the hint is corrupted.
        $carriers = $this->ifPairBlocks($file, null, false);
        $this->mintHashes($file, $carriers[0], $carriers[1]);
        $m1->range = new LineRange($m1->range->start - 1, $m1->range->end - 1);

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([new Cluster('F5555aaaa5555aaaa', [$m1, $m2], 1.0, true)], $carriers);

        self::assertSame(0, $loader->rebaseStats()['freshKeys']);
        self::assertGreaterThan(0, $loader->rebaseStats()['hashes']);
        self::assertSame(9, $m1->range->start, 'DP restores the member onto its own live body');
        self::assertSame([13, 15], [$m2->range->start, $m2->range->end]);
    }

    public function testTrustedFreshScanServesWhatTheRunMintedWithoutProofs(): void
    {
        // [m-2] run-provenance arm of the fast path. RefactorStage
        // announces trust on every NON-replayed run: positions and hashes
        // are then this process's own mint, and policing them is pure
        // waste. The same shrunken-hint block proves both faces: an
        // untrusted loader refuses the content-less strict hit and goes
        // loud (no live body matches the bogus hash), while the trusted
        // loader serves the run's own bytes at zero proof cost — trust
        // vouches for the block object exactly as the fresh scan does.
        $file = $this->write('r5e.php', self::decoyGeometry());
        $bogus = str_repeat('ab', 32);

        $plain = $this->decoyMembers($file);
        $plain[0]->structuralHash = $bogus;
        $plain[0]->unloadAst();
        $untrusted = $this->loaderWithConfig($file);
        try {
            $untrusted->resolve($plain[0]);
            self::fail('a hash no live body carries must starve loudly when untrusted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not relocate', $e->getMessage());
        }
        self::assertGreaterThan(0, $untrusted->rebaseStats()['hashes'], 'untrusted path still proofs');

        $trustedPair = $this->decoyMembers($file);
        $trustedPair[0]->structuralHash = $bogus;
        $trustedPair[0]->unloadAst();
        $trusted = $this->loaderWithConfig($file);
        $trusted->trustFreshScan();
        $trusted->rebaseClusters([new Cluster('F13579bdfcafebab', [$trustedPair[0]], 1.0, true)]);
        self::assertSame(['keys' => 0, 'freshKeys' => 0, 'hashes' => 0, 'memo' => 0, 'walks' => 0, 'degrades' => 0], $trusted->rebaseStats(),
            'a trusted run has nothing replayed — the sweep must be a no-op');

        $node = $trusted->resolve($trustedPair[0]);
        self::assertNotNull($node);
        self::assertSame([16, 19], [$trustedPair[0]->range->start, $trustedPair[0]->range->end],
            'trusted strict hit is served as identity, exactly as minted');
        self::assertSame(0, $trusted->rebaseStats()['hashes'], 'zero content proofs consumed');
    }

    // ------------------------------------ leg A: batched single-walk index

    /**
     * engine-031 / output-015 leg A acceptance: a file with B blocks is
     * walked ONCE per loader process. Eight blocks spanning seven groups
     * (two functions, three methods sharing a name across two classes,
     * an if, a foreach, a match) all resolve through one whole-file
     * index walk; the re-entry path and every pool consumer hit the same
     * memo, and a fresh loader proves the memo is per-instance (its own
     * walk budget starts at one, never zero-reused across processes).
     */
    public function testWholeFileIsWalkedOnceAcrossEveryBlockOfTheFile(): void
    {
        $file    = $this->write('b1.php', self::multiGroupFile());
        $members = $this->multiGroupMembers($file);
        self::assertCount(8, $members);
        foreach ($members as $b) {
            $b->unloadAst();
        }

        $loader = $this->loader();
        $served = [];
        foreach ($members as $i => $b) {
            $node = $loader->resolve($b);
            self::assertNotNull($node, "block $i must resolve");
            self::assertSame($b->ast, $node, "block $i must keep the attached identity");
            self::assertSame($b->range->start, $node->getStartLine());
            self::assertSame($b->range->end, $node->getEndLine());
            $served[$i] = $node;
        }
        self::assertSame(1, $loader->rebaseStats()['walks'],
            'eight blocks over one file — exactly one whole-file walk');

        // Re-entry over the claim ledger must serve the SAME node objects
        // from the SAME memo (identity, not reconstruction).
        foreach ($members as $b) {
            $b->unloadAst();
        }
        foreach ($members as $i => $b) {
            self::assertSame($served[$i], $loader->resolve($b), "block $i memo identity");
        }
        self::assertSame(1, $loader->rebaseStats()['walks'],
            'the re-entry path adds zero walks — batched index memo');

        // Per-loader scope: a fresh process is a fresh walk budget.
        $second = $this->loader();
        $again  = $this->multiGroupMembers($file);
        $again[0]->unloadAst();
        self::assertNotNull($second->resolve($again[0]));
        self::assertSame(1, $second->rebaseStats()['walks'], 'the index memo is per instance');
    }

    /**
     * The re-anchor path shares the same single walk: two stale-hint
     * twin members both land honestly (pure +2 insertion drift) while
     * the loader performs ONE whole-file traversal — pre-leg-A this
     * geometry paid a strict walk plus a pool walk per member.
     */
    public function testReanchoredResolutionsShareTheSingleIndexWalk(): void
    {
        $file = $this->write('b2.php', self::twoTwinIfs());
        $pair = $this->ifPairBlocks($file, null, false);
        [$upHint, $lowHint] = $pair;
        $hints = [[$upHint->range->start, $upHint->range->end], [$lowHint->range->start, $lowHint->range->end]];

        $this->insertAfterOpen($file, 2); // truths move to [11,13] and [15,17]

        [$m1, $m2] = $this->freshIfPair($file, $hints);
        $loader    = $this->loader();
        $loader->resolve($m1);
        $loader->resolve($m2);

        self::assertSame([11, 13], [$m1->range->start, $m1->range->end]);
        self::assertSame([15, 17], [$m2->range->start, $m2->range->end]);
        self::assertSame(1, $loader->rebaseStats()['walks'],
            'two re-anchors over one file — the pool rides the same single walk');
        self::assertSame(0, $loader->rebaseStats()['hashes'], 'no config threaded, no content gate');
    }

    /**
     * Batched span collection on the escalation side: two positional
     * groups in one file both fail the freshness proof and escalate.
     * Pre-leg-A each key paid its own whole-file pool walk (and each
     * later resolve walked again); the batched index serves every pool
     * and every strict/re-entry lookup from ONE traversal while the
     * pairing law itself stays untouched.
     */
    public function testEscalationPoolsAreBatchedPerFileNotPerGroup(): void
    {
        $file  = $this->write('b3.php', self::splitScopeIfs());
        $upper = $this->ifBlockIn($file, 'Upper', 1);          // live [9,11]
        $lower = $this->blockOfKind($file, 'if', 'Lower', 1);  // outer [20,24]
        $this->mintHashes($file, $upper, $lower);
        $upper->unloadAst();
        $lower->unloadAst();

        $this->insertAfterOpen($file, 2); // truths [11,13] / [22,26] / [23,25]

        $carriers = [
            $this->ifBlockIn($file, 'Upper', 1),
            $this->blockOfKind($file, 'if', 'Lower', 1),
            $this->blockOfKind($file, 'if', 'Lower', 2),
        ];
        $this->mintHashes($file, ...$carriers);

        $cluster = new Cluster('Fb1b2b3b4b5b6b7b', [$upper, $lower], 1.0, true);
        $loader  = $this->loaderWithConfig($file);
        $loader->rebaseClusters([$cluster], $carriers);

        $stats = $loader->rebaseStats();
        self::assertSame(2, $stats['keys'], 'Upper and Lower keys both swept');
        self::assertSame(0, $stats['freshKeys'], 'drifted spans defeat every booking');
        self::assertGreaterThan(0, $stats['hashes'], 'escalation pays the content law');
        self::assertSame(1, $stats['walks'], 'two escalated pools, one batched walk');

        self::assertNotNull($loader->resolve($upper));
        self::assertNotNull($loader->resolve($lower));
        self::assertSame([11, 13], [$upper->range->start, $upper->range->end]);
        self::assertSame([22, 26], [$lower->range->start, $lower->range->end]);
        self::assertSame(1, $loader->rebaseStats()['walks'], 'resolution rides the same memo');
    }

    /**
     * The pool's scope law survived the move to batched collection: a
     * same-kind stranger in ANOTHER class that scores strictly nearer
     * the stale hint than the member's true node must never enter the
     * pool. (Discovered by this leg's mutation sweep — the pre-leg-A
     * suite never made the class filter decisive, so a mutant dropping
     * it passed everywhere; this pin closes that gap for good.)
     */
    public function testPoolScopeLawSurvivesTheBatchedIndex(): void
    {
        $file  = $this->write('b4.php', self::scopeSplitNearHint());
        $truth = $this->blockOfKind($file, 'if', 'Alpha', 1); // live [9,11]
        $member = new Block($file, new LineRange(17, 20), 'if', 'SG', 'Alpha', null, $truth->ast);
        $member->unloadAst();

        $loader = $this->loader();
        $node   = $loader->resolve($member);

        self::assertNotNull($node);
        self::assertSame([9, 11], [$node->getStartLine(), $node->getEndLine()]);
        self::assertSame([9, 11], [$member->range->start, $member->range->end],
            'the nearer-but-cross-class stranger must never be served');
        self::assertSame(1, $loader->rebaseStats()['walks'], 'one walk serves the whole re-anchor');
    }

    // ------------------------------------------------- candidate memo (leg B)

    /**
     * engine-031 / output-015 / output-040 leg B on the multi-class
     * rebase census (r6b geometry, three hash classes over one live pool):
     * the escalation asks every class the same question about every pool
     * candidate, so pre-memo the sweep paid clone + normalize + hash once
     * PER (class × candidate) — nine chains for three nodes. The
     * spl_object_id memo collapses it to one chain per distinct candidate
     * node; the later classes ride the stored hashes, and the pairing
     * outcomes stay bit-identical to the r6b pins.
     */
    public function testEscalationNormalizesEachLiveCandidateOnceAcrossClasses(): void
    {
        $file = $this->write('b5.php', self::crossScopeOrig());
        $orig = $this->allIfBlocks($file);
        [$i1, $i2, $i3] = $orig;
        $this->mintHashes($file, $i1, $i2, $i3);
        self::assertCount(3, array_unique([$i1->structuralHash, $i2->structuralHash, $i3->structuralHash]),
            'three distinct hash classes share the one positional key');
        $spans = array_map(static fn (Block $b): array => [$b->range->start, $b->range->end], $orig);
        foreach ($orig as $b) {
            $b->unloadAst();
        }

        file_put_contents($file, self::crossScopeSwapped());
        $live = $this->allIfBlocks($file);
        $this->mintHashes($file, ...$live);

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([new Cluster('Fb5memo000000001', [$i1, $i2, $i3], 1.0, true)], $live);

        $stats = $loader->rebaseStats();
        self::assertSame(0, $stats['freshKeys'], 'the crossing must still escalate');
        self::assertSame(3, $stats['hashes'], 'O(L): three live candidates pay three chains, never classes × candidates');
        self::assertSame(6, $stats['memo'], 'the two later classes ride the memo on every candidate');
        self::assertSame($spans[0], [$i1->range->start, $i1->range->end], 'same rebase outcome: keep1 member stays home');
        self::assertSame($spans[2], [$i2->range->start, $i2->range->end], 'same rebase outcome: move2 follows its body');
        self::assertSame($spans[1], [$i3->range->start, $i3->range->end], 'same rebase outcome: move3 follows its body');

        $printer = new Standard();
        foreach ([[$i1, 'keep1'], [$i2, 'move2'], [$i3, 'move3']] as [$member, $marker]) {
            $node = $loader->resolve($member);
            self::assertNotNull($node);
            self::assertStringContainsString($marker, $printer->prettyPrint([$node]),
                "attached bytes must belong to the member itself ({$marker})");
        }
        self::assertSame(3, $loader->rebaseStats()['hashes'], 'the claim-ledger re-entry costs zero re-normalisation');
        self::assertSame(6, $loader->rebaseStats()['memo'], 'and it never touches the candidate memo either');
    }

    /**
     * The duplicate-hash-collision fixture answers the memo's keying law
     * from the resolve side: two live candidates share ONE structural hash
     * (the list-assign twins) and each is its own memo entry, while every
     * repeated decision — the second member's whole pool filter over the
     * four already-paid nodes — rides the memo. Match outcomes are the
     * honest forward pairing the pre-memo chain produced.
     */
    public function testMatchDecisionsOverTheDuplicateHashPoolAreMemoizedPerNode(): void
    {
        $file = $this->write('b6.php', self::decoyGeometry());
        $this->deleteFileLines($file, 6, 10);       // live truths [6,9] + [14,17]

        [$n2, $n1] = $this->decoyMembers($file, [[24, 27], [16, 19]]);
        $this->mintHashes($file, $n1, $n2);
        $n1->unloadAst();
        $n2->unloadAst();

        $loader = $this->loaderWithConfig($file);
        $loader->resolve($n2);
        $loader->resolve($n1);

        self::assertSame([14, 17], [$n2->range->start, $n2->range->end], 'same outcome as the pre-memo chain');
        self::assertSame([6, 9], [$n1->range->start, $n1->range->end]);

        $stats = $loader->rebaseStats();
        self::assertSame(4, $stats['hashes'], 'one chain per distinct live candidate — the twins keep two entries');
        self::assertSame(4, $stats['memo'], "the second member's four decisions all rode the memo");
    }

    /**
     * Memo scope law: like the batched index, the candidate memo is per
     * loader instance — a fresh process re-pays the same distinct-node
     * bill and reaches the same outcomes (the per-instance law leg A
     * pinned for walks, now pinned for re-normalisations).
     */
    public function testCandidateMemoIsScopedToTheLoaderInstance(): void
    {
        $file = $this->write('b7.php', self::decoyGeometry());
        $this->deleteFileLines($file, 6, 10);

        [$n2, $n1] = $this->decoyMembers($file, [[24, 27], [16, 19]]);
        $this->mintHashes($file, $n1, $n2);
        $n1->unloadAst();
        $n2->unloadAst();

        $first = $this->loaderWithConfig($file);
        $first->resolve($n2);
        $first->resolve($n1);

        [$m2, $m1] = $this->decoyMembers($file, [[24, 27], [16, 19]]);
        $this->mintHashes($file, $m1, $m2);
        $m1->unloadAst();
        $m2->unloadAst();

        $second = $this->loaderWithConfig($file);
        $second->resolve($m2);
        $second->resolve($m1);

        self::assertSame([14, 17], [$m2->range->start, $m2->range->end], 'identical outcomes');
        self::assertSame([6, 9], [$m1->range->start, $m1->range->end]);
        self::assertSame($first->rebaseStats()['hashes'], $second->rebaseStats()['hashes'],
            'a fresh loader carries a fresh candidate memo — no cross-process reuse');
        self::assertSame(4, $second->rebaseStats()['memo'], 'the per-instance bill repeats in full');
    }

    public function testCrossClassTranspositionEscalatesByClassBuckets(): void
    {
        // [C-1], the reviewer's attack: two DISTINCT-content guards trade
        // whole bodies while both stay extracted — every corpus token
        // survives (a legitimate cache HIT) and the span multiset is
        // slot-preserved, so the r5 geometry-only proof booked this key
        // and served each member the SIBLING's bytes silently. The
        // class-scoped proof sees every hash-class stranded at the other
        // slot, escalates to the full content law, and re-anchors both
        // members onto their own bodies — loud-or-correct, never silent.
        $file = $this->write('r6a.php', self::transposedGuardsOrig());
        [$a1, $a2] = $this->allIfBlocks($file);
        $this->mintHashes($file, $a1, $a2);
        self::assertNotSame($a1->structuralHash, $a2->structuralHash,
            'two distinct-content guards occupy two hash classes');
        $slot1 = [$a1->range->start, $a1->range->end];
        $slot2 = [$a2->range->start, $a2->range->end];
        $a1->unloadAst();
        $a2->unloadAst();

        file_put_contents($file, self::transposedGuardsSwapped());
        [$c1, $c2] = $this->allIfBlocks($file);
        $this->mintHashes($file, $c1, $c2);
        self::assertSame($slot1, [$c1->range->start, $c1->range->end], 'slots survive the swap');
        self::assertSame($slot2, [$c2->range->start, $c2->range->end]);
        self::assertSame($a2->structuralHash, $c1->structuralHash, 'the ONER body moved to slot 1');

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([new Cluster('Fcafe000000000001', [$a1, $a2], 1.0, true)], [$c1, $c2]);

        $stats = $loader->rebaseStats();
        self::assertSame(0, $stats['freshKeys'], 'a transposition must never book fresh');
        self::assertGreaterThan(0, $stats['hashes'], 'escalation pays the content law');
        self::assertSame($slot2, [$a1->range->start, $a1->range->end], 'ALPHA member re-anchors onto ALPHA bytes');
        self::assertSame($slot1, [$a2->range->start, $a2->range->end], 'ONER member re-anchors onto ONER bytes');

        $printer = new Standard();
        $n1 = $loader->resolve($a1);
        $n2 = $loader->resolve($a2);
        self::assertNotNull($n1);
        self::assertNotNull($n2);
        $p1 = $printer->prettyPrint([$n1]);
        $p2 = $printer->prettyPrint([$n2]);
        self::assertStringContainsString('ALPHA', $p1, 'the attached AST IS the member’s own body');
        self::assertStringNotContainsString('ONER', $p1);
        self::assertStringContainsString('ONER', $p2);
        self::assertStringNotContainsString('ALPHA', $p2);
    }

    public function testCrossScopeTranspositionEscalatesByClassBuckets(): void
    {
        // Second geometry family (my [C-1] audit extension): a top-level
        // guard trades bodies with a same-kind guard NESTED inside a
        // function. if-blocks carry no scope-binding fields (name null,
        // class null, same namespace), so all three share ONE positional
        // group, and the 1-for-1 exchange preserves the span multiset —
        // pure geometry books it while the swapped classes are stranded.
        // Class buckets see the stranding and escalate; the full law
        // re-anchors all three guards onto their own bytes.
        $file = $this->write('r6b.php', self::crossScopeOrig());
        $orig = $this->allIfBlocks($file);
        self::assertCount(3, $orig);
        [$i1, $i2, $i3] = $orig;
        $this->mintHashes($file, $i1, $i2, $i3);
        self::assertNotSame($i2->structuralHash, $i3->structuralHash);
        $spans = array_map(static fn (Block $b): array => [$b->range->start, $b->range->end], $orig);
        foreach ($orig as $b) {
            $b->unloadAst();
        }

        file_put_contents($file, self::crossScopeSwapped());
        $live = $this->allIfBlocks($file);
        $this->mintHashes($file, ...$live);
        self::assertSame($spans, array_map(static fn (Block $b): array => [$b->range->start, $b->range->end], $live),
            'the positional span multiset survives untouched');

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([new Cluster('Fcafe000000000002', [$i1, $i2, $i3], 1.0, true)], $live);

        $stats = $loader->rebaseStats();
        self::assertSame(0, $stats['freshKeys'], 'a cross-scope crossing must escalate');
        self::assertGreaterThan(0, $stats['hashes']);
        self::assertSame($spans[0], [$i1->range->start, $i1->range->end]);
        self::assertSame($spans[2], [$i2->range->start, $i2->range->end], 'the M2 member lands where the M2 body went');
        self::assertSame($spans[1], [$i3->range->start, $i3->range->end], 'the M3 member lands where the M3 body went');

        $printer = new Standard();
        foreach ([[$i1, 'keep1'], [$i2, 'move2'], [$i3, 'move3']] as [$member, $marker]) {
            $node = $loader->resolve($member);
            self::assertNotNull($node);
            self::assertStringContainsString($marker, $printer->prettyPrint([$node]),
                "attached bytes must belong to the member itself ({$marker})");
        }
    }

    public function testSameClassPermutationBooksFreshAndIsSpanHarmless(): void
    {
        // Semantics ruling (condition 4): aggressive normalization FOLDS
        // literals, so '$out += 1' and '$out += 2' guards are ONE hash
        // class. Exchanging their bodies keeps every class bucket
        // span-identical — booking fresh is CORRECT here, not a hole:
        // ApplyExtractor rewrites BY SPAN (rewriteMemberCallSite
        // :320-352 re-parses from disk; findNodeInStmts :357-380 matches
        // kind+range+name only), hole VALUES are read from the node AT
        // each slot, and generalizedAst/holes/holePaths come from the
        // resolve-ATTACHED ASTs — any bijection inside one hash class
        // yields identical signatures, hole tables, and patches; the
        // per-member rows stay set-equal. Only CROSS-class motion is
        // observable downstream, and that is exactly what buckets police.
        $file = $this->write('r6c.php', self::sameClassPermuteOrig());
        [$p1, $p2] = $this->allIfBlocks($file);
        $this->mintHashes($file, $p1, $p2);
        self::assertSame($p1->structuralHash, $p2->structuralHash, 'folded literals share one class');
        $s1 = [$p1->range->start, $p1->range->end];
        $s2 = [$p2->range->start, $p2->range->end];
        $p1->unloadAst();
        $p2->unloadAst();

        file_put_contents($file, self::sameClassPermuteSwapped()); // bytes differ, class identical
        [$c1, $c2] = $this->allIfBlocks($file);
        $this->mintHashes($file, $c1, $c2);

        $loader = $this->loaderWithConfig($file);
        $loader->rebaseClusters([new Cluster('Fcafe000000000003', [$p1, $p2], 1.0, true)], [$c1, $c2]);

        $stats = $loader->rebaseStats();
        self::assertSame(1, $stats['freshKeys'], 'within-class permutation is immaterial — booking stays lawful');
        self::assertSame(0, $stats['hashes']);
        self::assertSame($s1, [$p1->range->start, $p1->range->end]);
        self::assertSame($s2, [$p2->range->start, $p2->range->end]);
    }

    public function testWarmTranspositionAtCliLevelStaysOnTruth(): void
    {
        // End-to-end [C-1] replay through the real stages: the cold run
        // SAVES the cluster cache; a whole-statement transposition of
        // file1 preserves every corpus token, so the warm run genuinely
        // REPLAYS (asserted via clustersReplayed); the sweep — given the
        // live block corpus — must escalate and re-anchor both file1
        // members onto their own bodies, ids unmoved.
        $dir = $this->dir . '/r6cli';
        @mkdir($dir, 0o777, true);
        file_put_contents($dir . '/file1.php', self::corpswpFile1());
        file_put_contents($dir . '/file2.php', self::corpswpFile2());

        $config = new Config(paths: [$dir], exclude: [], minBlockSize: 1, cacheDir: $dir . '/cc');
        $cold = new PipelineState($config);
        (new ScanningStage())->run($cold, new NullOutput());
        (new PreprocessStage(false))->run($cold, new NullOutput());
        (new ClusterStage(false))->run($cold, new NullOutput());
        self::assertFalse($cold->clustersReplayed, 'a cold run must not claim a replay');
        self::assertCount(2, $cold->clusters);

        file_put_contents($dir . '/file1.php', self::corpswpFile1Swapped());
        $warm = new PipelineState($config);
        (new ScanningStage())->run($warm, new NullOutput());
        (new PreprocessStage(false))->run($warm, new NullOutput());
        (new ClusterStage(false))->run($warm, new NullOutput());
        self::assertTrue($warm->clustersReplayed, 'a token-preserving transposition must replay');

        $loader = new BlockAstLoader(new AstCache($dir . '/ast'), new AstParser(), $config);
        $loader->rebaseClusters($warm->clusters, $warm->blocks);
        self::assertSame(1, $loader->rebaseStats()['freshKeys'],
            'only the untouched file2 key books fresh; the transposing file1 key escalates');

        // CLUSTER-KEYED truth (never slot-relative — a slot-relative check
        // passes vacuously on the pre-fix bug, whose members are
        // self-consistently mislabelled). file2 never moved, so the cold
        // run names which id owns ALPHA bytes; after the swap the live
        // ALPHA body sits on the line containing 'ALPHA1', and the ALPHA
        // cluster's file1 member MUST cover exactly that line.
        $alphaLine = null;
        $onerLine = null;
        foreach (file($dir . '/file1.php') as $i => $line) {
            if ($alphaLine === null && str_contains($line, 'ALPHA1')) {
                $alphaLine = $i + 1;
            }
            if ($onerLine === null && str_contains($line, 'ONER1')) {
                $onerLine = $i + 1;
            }
        }
        self::assertNotNull($alphaLine);
        self::assertNotNull($onerLine);
        self::assertNotSame($alphaLine, $onerLine, 'the swap moved the bodies past each other');

        $f2AlphaLine = null;
        foreach (file($dir . '/file2.php') as $i => $line) {
            if ($f2AlphaLine === null && str_contains($line, 'ALPHA1')) {
                $f2AlphaLine = $i + 1;
            }
        }
        self::assertNotNull($f2AlphaLine, 'file2 (never swapped) keeps its ALPHA body');
        $alphaId = null;
        foreach ($cold->clusters as $cluster) {
            foreach ($cluster->members as $member) {
                if (
                    str_ends_with($member->file, '/file2.php')
                    && $member->range->start <= $f2AlphaLine
                    && $f2AlphaLine <= $member->range->end
                ) {
                    $alphaId = $cluster->id;
                }
            }
        }
        self::assertNotNull($alphaId, 'cold run identifies the ALPHA cluster');

        $printer = new Standard();
        $seen = 0;
        foreach ($warm->clusters as $cluster) {
            foreach ($cluster->members as $member) {
                if (!str_ends_with($member->file, '/file1.php')) {
                    continue;
                }
                ++$seen;
                $own = $cluster->id === $alphaId ? $alphaLine : $onerLine;
                self::assertTrue(
                    $member->range->start <= $own && $own <= $member->range->end,
                    'cluster ' . $cluster->id . ($cluster->id === $alphaId ? ' (ALPHA)' : ' (ONER)')
                    . ' must carry the file1 member covering live line ' . $own
                    . ', got [' . $member->range->start . ',' . $member->range->end . ']'
                );
                $node = $loader->resolve($member);
                self::assertNotNull($node);
                $body = $printer->prettyPrint([$node]);
                self::assertTrue(
                    str_contains($body, $cluster->id === $alphaId ? 'ALPHA' : 'ONER'),
                    'attached AST must be the members own body'
                );
            }
        }
        self::assertSame(2, $seen, 'both file1 members were relocated');
        $coldIds = array_map(static fn (Cluster $c): string => $c->id, $cold->clusters);
        $warmIds = array_map(static fn (Cluster $c): string => $c->id, $warm->clusters);
        sort($coldIds);
        sort($warmIds);
        self::assertSame($coldIds, $warmIds, 'content-derived ids are unmoved by the fix (and by the attack)');
    }

    // ------------------------------------------------- once-S87 dup-root corpus

    /**
     * The DET-04 crash shape, pinned at the stage-chain level: `analyze
     * src src` used to walk the tree twice, and the second twin starved
     * the loader's claim ledger (findStrict excludes claimed nodes, the
     * findReanchored pool runs empty) until a resolve() died loud —
     * 'could not relocate'. The cure is upstream (ScanningStage collapses
     * roots by disk identity), so the requirement on the loader is:
     * never see the poisoned corpus again. A duplicate-root run must be
     * indistinguishable from the single-root run — same files, same
     * unique block ids, same structural hashes and ranges, same
     * content-derived cluster ids — and every member must still resolve
     * honestly (zero degrades) from the deduped state.
     */
    public function testDedupedDuplicateRootRunIsIndistinguishableAndServeable(): void
    {
        $dir = $this->dir . '/s87corp';
        @mkdir($dir . '/Nested', 0o777, true);
        file_put_contents($dir . '/file1.php', self::corpswpFile1());
        file_put_contents($dir . '/Nested/file2.php', self::corpswpFile1());

        $run = function (array $paths, string $cacheDir, string $astDir): PipelineState {
            $config = new Config(paths: $paths, exclude: [], minBlockSize: 1, cacheDir: $cacheDir);
            $state = new PipelineState($config);
            (new ScanningStage())->run($state, new NullOutput());
            (new PreprocessStage(false))->run($state, new NullOutput());
            (new ClusterStage(false))->run($state, new NullOutput());
            self::assertNotEmpty($state->clusters, 'the fixture must produce real clusters');
            $loader = new BlockAstLoader(new AstCache($astDir), new AstParser(), $config);
            $loader->rebaseClusters($state->clusters, $state->blocks);
            foreach ($state->clusters as $cluster) {
                foreach ($cluster->members as $member) {
                    $member->unloadAst();
                    self::assertNotNull(
                        $loader->resolve($member),
                        'every member of the deduped corpus resolves — the pre-fix second twin died here'
                    );
                }
            }
            self::assertSame(0, $loader->rebaseStats()['degrades'], 'an honest corpus never degrades');
            return $state;
        };

        $single = $run([$dir], $this->dir . '/s87cc1', $this->dir . '/s87ast1');
        $dup    = $run([$dir, $dir], $this->dir . '/s87cc2', $this->dir . '/s87ast2');

        self::assertSame($single->totalFiles, $dup->totalFiles,
            'duplicate roots collapse to the single-scan file census');

        $ids = array_map(static fn (Block $b): string => (string) $b->id, $dup->blocks);
        self::assertSame(count($ids), count(array_unique($ids)), 'no duplicate block ids in the corpus');

        $sig = static function (PipelineState $s): array {
            $rows = [];
            foreach ($s->blocks as $b) {
                $rows[] = $b->id . '|' . $b->structuralHash . '|' . $b->file . '|'
                    . $b->range->start . '-' . $b->range->end;
            }
            sort($rows);
            $clusterIds = array_map(static fn (Cluster $c): string => $c->id, $s->clusters);
            sort($clusterIds);
            return [$rows, $clusterIds];
        };
        self::assertSame($sig($single), $sig($dup),
            'the duplicate-root report is byte-identical (ids, hashes, ranges, clusters) to the single-root one');
    }

    /**
     * DET-07 loader half: relocation of identical-hint members is decided
     * by content and group geometry, never by the order the members
     * arrived. The same stale decoyGeometry pair, fed once in file order
     * and once reversed (fresh blocks, fresh loader), must land on the
     * same truth spans with the same stats — the multiset of ranges is
     * what downstream bytes depend on, and the twins are byte-equal, so
     * an arrival-order-dependent assignment would be unobservable here
     * precisely because it must not exist.
     */
    public function testReversedMemberArrivalAnchorsTheSameTruthSpans(): void
    {
        $file = $this->write('s87-shuffle.php', self::decoyGeometry());
        $hints = [[13, 16], [21, 24]]; // stale: live twins sit at 16-19 / 24-27

        $anchor = function (array $membersOrder, string $clusterId, string $astDir) use ($file, $hints): array {
            $pair = $this->decoyMembers($file, $hints);
            $members = [$pair[$membersOrder[0]], $pair[$membersOrder[1]]];
            $this->mintHashes($file, ...$members);
            foreach ($members as $m) {
                $m->unloadAst();
            }
            $cluster = new Cluster($clusterId, $members, 1.0, true);
            $loader = new BlockAstLoader(new AstCache($astDir), new AstParser(), Config::defaults([$file]));
            $loader->rebaseClusters([$cluster]);
            $ranges = [];
            foreach ($cluster->members as $m) {
                self::assertNotNull($loader->resolve($m), 'arrival order never starves a claim');
                $ranges[] = [$m->range->start, $m->range->end];
            }
            sort($ranges);
            $stats = $loader->rebaseStats();
            return [$ranges, $stats['keys'], $stats['degrades']];
        };

        $forward = $anchor([0, 1], 'Fs87shuffle0000001', $this->dir . '/s87astF');
        $reverse = $anchor([1, 0], 'Fs87shuffle0000002', $this->dir . '/s87astR');

        self::assertSame([[16, 19], [24, 27]], $forward[0], 'file-order arrival lands on the live twins');
        self::assertSame($forward, $reverse, 'reversed arrival is indistinguishable');
    }

    /**
     * The scan-level collapse removes the poisoned corpus, but the
     * loader's loud failure remains the last belt for genuinely-starved
     * claims: two DISTINCT block objects over the single remaining live
     * body — the first claims it, the second must still throw 'could not
     * relocate'. Silent double-serve of one node would hand identical
     * ASTs to different owners, which is exactly what the pre-fix
     * duplicate scan did by accident; the honest answer stays a fail-loud,
     * and this step changed nothing on this path (BlockAstLoader src
     * carries zero once-S87 edits — this pin proves it stayed strict).
     */
    public function testStrictBackstopStillThrowsOnGenuinelyStarvedSecondClaim(): void
    {
        $file = $this->write('s87-starve.php', self::decoyGeometry());
        // Only one live `$x > 4` twin remains in the rewritten bytes.
        file_put_contents($file, "<?php\n\nnamespace F1Land;\n\nfunction twin_gate(int \$x): int {\n"
            . "    if (\$x > 4) {\n        echo 'only';\n        \$junk = 1;\n    }\n"
            . "    return \$x;\n}\n");
        $first = $this->decoyMembers($file)[0];   // hint == live truth, real twin content
        $this->mintHashes($file, $first);
        // A second, distinct owner over the same body — the exact pre-fix
        // twin shape, rebuilt by hand from the same node and hash.
        $second = new Block(
            $file,
            new LineRange($first->range->start, $first->range->end),
            $first->kind,
            $first->namespace,
            $first->class,
            $first->name,
            $first->ast,
        );
        $second->structuralHash = $first->structuralHash;
        $first->unloadAst();
        $second->unloadAst();

        $loader = $this->loaderWithConfig($file);
        self::assertNotNull($loader->resolve($first), 'the first honest claim is served');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not relocate/');
        $loader->resolve($second);
    }

    /**
     * engine-023 (cross-generation alias): the claim ledger's exclusion is
     * PHYSICAL, so it must be read across ALL groups — the group key
     * `file|kind|name|namespace|class` is a lineage label, not a boundary
     * of byte identity. Two stale generations of the same physical code
     * whose namespace field diverged (a function copied into a new
     * namespace, body byte-identical so the shared structuralHash sails
     * through the [M-1] content gate both ways) hint the SAME span; the
     * strict triple carries no scope law, so pre-fix the second group —
     * whose per-group ledger saw no foreign claim — strict-matched the
     * node the first group already owned, and one AST object served two
     * members. Post-fix each generation lands on its own live node.
     */
    public function testTwoGenerationsSharingAHintNeverAliasOneNode(): void
    {
        $file = $this->write('e23-alias.php', "<?php\n\nnamespace Old\\Gen;\n\n"
            . "function gate(int \$x): int {\n    if (\$x > 4) {\n        return 1;\n    }\n    return 0;\n}\n\n"
            . "namespace New\\Gen;\n\n"
            . "function gate(int \$x): int {\n    if (\$x > 4) {\n        return 1;\n    }\n    return 0;\n}\n");

        // Bind the hints + hashes to the real live bodies (kind function,
        // declared name, divergent scope) through the same mint recipe the
        // preprocessor uses. Both hint the OLD copy's span (5..10); the
        // carrier nodes differ in scope but are byte-identical bodies.
        $stmts = $this->parser->parseFile($file) ?? [];
        $funcs = (new NodeFinder())->find(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\Function_
        );
        self::assertCount(2, $funcs);
        $hint = new LineRange(5, 10);
        $old  = new Block($file, $hint, 'function', 'Old\Gen', null, 'gate', $funcs[0]);
        $new  = new Block($file, new LineRange($hint->start, $hint->end), 'function', 'New\Gen', null, 'gate', $funcs[1]);
        $this->mintHashes($file, $old, $new);
        self::assertSame($old->structuralHash, $new->structuralHash, 'byte-identical bodies share one hash');
        $old->unloadAst();
        $new->unloadAst();

        $loader = $this->loaderWithConfig($file);
        $nodeOld = $loader->resolve($old);
        $nodeNew = $loader->resolve($new);

        self::assertNotNull($nodeOld);
        self::assertNotNull($nodeNew);
        // The whole point: distinct AST objects, one per generation.
        // Pre-fix the second resolve() re-served the first group's claim
        // (empty per-group exclusion) and this identity check aliased.
        self::assertNotSame($nodeOld, $nodeNew, 'two groups must never share one live node');
        self::assertSame(5, $nodeOld->getStartLine(), 'the old lineage keeps its own copy');
        self::assertSame(14, $nodeNew->getStartLine(), 'the new lineage re-anchors onto ITS copy');
        self::assertSame([5, 10], [$old->range->start, $old->range->end]);
        self::assertSame([14, 19], [$new->range->start, $new->range->end]);
        self::assertSame($nodeOld, $old->ast);
        self::assertSame($nodeNew, $new->ast);
    }

    /**
     * engine-023 (documented-refusal leg): one live twin, two stale
     * generations whose namespace diverged — the ghost lineage's first
     * strict claim is honoured (the strict triple stays scope-free, [M-1]
     * gate unchanged), and the second generation now LOUDLY refuses instead
     * of silently aliasing the occupied node: an empty survivor-less pool
     * (its only scope twin is physically claimed across the group seam)
     * keeps resolve()'s RuntimeException backstop. Never one shared node.
     */
    public function testSecondGenerationRefusesLoudlyInsteadOfAliasingTheOccupiedNode(): void
    {
        $file = $this->write('e23-refuse.php', "<?php\n\nnamespace New\\Gen;\n\n"
            . "function gate(int \$x): int {\n    if (\$x > 4) {\n        return 1;\n    }\n    return 0;\n}\n");

        $stmts = $this->parser->parseFile($file) ?? [];
        $live  = (new NodeFinder())->find(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\Function_
        );
        self::assertCount(1, $live);

        // Both members hint the single live span; one carries the pre-move
        // namespace, the other the live one. Same node carrier mints the
        // same hash for both (byte-identity — the [M-1] gate passes both).
        $ghost = new Block($file, new LineRange(5, 10), 'function', 'Old\Gen', null, 'gate', $live[0]);
        $true  = new Block($file, new LineRange(5, 10), 'function', 'New\Gen', null, 'gate', $live[0]);
        $this->mintHashes($file, $ghost, $true);
        $ghost->unloadAst();
        $true->unloadAst();

        $loader = $this->loaderWithConfig($file);
        $first  = $loader->resolve($ghost); // strict, scope-free: served
        self::assertNotNull($first);

        // Pre-fix the second resolve() returned THE SAME node object (the
        // ghost's claim lived in a different group and was invisible to
        // this ledger). Post-fix the node is taken across groups, the
        // scope pool runs empty, and the refusal is loud.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not relocate/');
        $loader->resolve($true);
    }

    /**
     * engine-S27 (engine-029 / PERF-OP-X01) equality harness: over a
     * synthetic 3k-entry corpus, the derived (start,end) span map and
     * the (kind, namespace, class[, name]) scope buckets must serve the
     * SAME entries the removed per-query linear scans served, in the
     * same NodeTraverser order. The reference is a verbatim
     * re-implementation of the old loops over the flat per-file list
     * (read once via reflection — pre-change, that list IS what every
     * query scanned); the new path runs through the private methods
     * production uses. Sampled named queries hit every distinct
     * (kind, ns, class) shape; the structurally decisive spans — the
     * compact same-line else-if pair (two If_ entries on one span, the
     * engine-040 nesting law now riding the bucket order) and the
     * one-line function (function and if entries sharing one span,
     * split only by the kind arm) — are all covered explicitly, plus
     * the taken-exclusion skip and the exhausted-bucket null the ledger
     * law still owes at both shapes.
     */
    public function testDerivedMapsServeExactlyWhatTheLinearScansServedOverThreeThousandEntries(): void
    {
        $file   = $this->write('k3.php', self::threeKCorpus());
        $loader = $this->loader();

        // Force the one batched walk, then read the flat order authority.
        $warm = $this->functionBlock($file, 'probe_0000');
        $warm->unloadAst();
        $loader->resolve($warm);
        $indexProp = new \ReflectionProperty($loader, 'index');
        $indexProp->setAccessible(true);
        /** @var list<array{node: Node, kind: string, name: string|null, namespace: string|null, class: string|null, start: int, end: int}> $flat */
        $flat = $indexProp->getValue($loader)[$file];
        self::assertGreaterThanOrEqual(3000, count($flat), 'corpus must present at least 3k index entries');

        $strictProp = new \ReflectionMethod($loader, 'findStrict');
        $strictProp->setAccessible(true);
        $scopeProp  = new \ReflectionMethod($loader, 'scopeCandidates');
        $scopeProp->setAccessible(true);

        // The removed linear scans, verbatim, against the flat list.
        $strictRef = static function (Block $b, array $taken) use ($flat): ?Node {
            foreach ($flat as $entry) {
                if ($entry['start'] !== $b->range->start || $entry['end'] !== $b->range->end) {
                    continue;
                }
                if ($entry['kind'] !== $b->kind) {
                    continue;
                }
                if ($b->name !== null && $entry['name'] !== $b->name) {
                    continue;
                }
                if (isset($taken[spl_object_id($entry['node'])])) {
                    continue;
                }
                return $entry['node'];
            }
            return null;
        };
        $scopeRef = static function (Block $b) use ($flat): array {
            $out = [];
            foreach ($flat as $entry) {
                if ($entry['kind'] !== $b->kind) {
                    continue;
                }
                if ($entry['class'] !== $b->class) {
                    continue;
                }
                if ($entry['namespace'] !== $b->namespace) {
                    continue;
                }
                if ($b->name !== null && $entry['name'] !== $b->name) {
                    continue;
                }
                $out[] = $entry;
            }
            return $out;
        };
        $proj = static fn (array $es): string => implode(';', array_map(
            static fn (array $e): string => spl_object_id($e['node']) . '#' . $e['start'] . '-' . $e['end']
                . '#' . $e['kind'] . '#' . ($e['name'] ?? '~'),
            $es
        ));
        $node = static fn (?Node $n): string => $n === null ? 'null' : (string) spl_object_id($n);

        /** @var array<int, list<int>> $spanHits for finding the collision spans */
        $spanHits = [];
        foreach ($flat as $i => $e) {
            $spanHits[$e['start'] . ':' . $e['end']][] = $i;
        }

        // Query set 1: every flat entry as a same-shape block — but only
        // the structurally decisive ones and a named-kind sample run the
        // reference (keeps the harness at a few dozen full scans, never
        // a quadratic one in CI).
        $query = static function (array $e) use ($file): Block {
            return new Block($file, new LineRange($e['start'], $e['end']), $e['kind'],
                $e['namespace'], $e['class'], $e['name'], new Node\Stmt\Nop());
        };
        foreach ($flat as $i => $e) {
            $collision = count($spanHits[$e['start'] . ':' . $e['end']]) > 1;
            if (!$collision && $i % 150 !== 0) {
                continue;
            }
            $b = $query($e);
            self::assertSame($node($strictRef($b, [])), $node($strictProp->invoke($loader, $b, [])),
                "strict equality at entry $i (kind {$e['kind']}, span {$e['start']}-{$e['end']}, name " . ($e['name'] ?? '~') . ')');
            if ($e['name'] !== null) {
                // nameless twin: the old scan skipped the name arm entirely;
                // the family bucket must answer the same pool in the same order.
                $anon = new Block($file, $b->range, $b->kind, $b->namespace, $b->class, null, new Node\Stmt\Nop());
                self::assertSame($node($strictRef($anon, [])), $node($strictProp->invoke($loader, $anon, [])),
                    "strict nameless twin at entry $i");
            }
        }

        // Query set 2: scope equality over one representative of EVERY
        // distinct (kind, ns, class) shape, named and family arms.
        $shapes = [];
        foreach ($flat as $i => $e) {
            $key = $e['kind'] . '|' . ($e['namespace'] ?? '~') . '|' . ($e['class'] ?? '~');
            $shapes[$key] ??= $i;
        }
        foreach ($shapes as $key => $i) {
            $named  = $query($flat[$i]);
            self::assertSame($proj($scopeRef($named)), $proj($scopeProp->invoke($loader, $named)),
                "scope equality (named arm) over shape $key");
            $anon = new Block($file, $named->range, $named->kind, $named->namespace, $named->class, null, new Node\Stmt\Nop());
            self::assertSame($proj($scopeRef($anon)), $proj($scopeProp->invoke($loader, $anon)),
                "scope equality (family arm) over shape $key");
        }
        $miss = new Block($file, new LineRange(1, 2), 'function', 'K3', null, 'probe_zzzz_absent', new Node\Stmt\Nop());
        self::assertSame($proj($scopeRef($miss)), $proj($scopeProp->invoke($loader, $miss)),
            'an absent name must serve the same empty pool');

        // Query set 3: the engine-040 nesting law rides the bucket order —
        // taken exclusion walks the SAME span bucket, first-untaken wins.
        $duoKey = null;
        foreach ($spanHits as $k => $idxs) {
            $kinds = array_map(static fn (int $i): string => $flat[$i]['kind'], $idxs);
            if (count($idxs) > 1 && count(array_unique($kinds)) === 1 && $kinds[0] === 'if') {
                $duoKey = $k;
                break;
            }
        }
        self::assertNotNull($duoKey, 'the else-if line must present two same-kind same-span entries');
        [$outerI, $innerI] = $spanHits[$duoKey];
        $onOneLine = $query($flat[$outerI]); // nameless if on the chain's span
        self::assertSame($node($strictRef($onOneLine, [])), $node($strictProp->invoke($loader, $onOneLine, [])),
            'bucket order answers the outer node first, exactly like the old scan');
        $takenOuter = [spl_object_id($flat[$outerI]['node']) => true];
        self::assertSame($node($strictRef($onOneLine, $takenOuter)), $node($strictProp->invoke($loader, $onOneLine, $takenOuter)),
            'with the outer claimed, the physically distinct inner node is served — not shadowed');
        $takenBoth = $takenOuter + [spl_object_id($flat[$innerI]['node']) => true];
        self::assertSame($node($strictRef($onOneLine, $takenBoth)), $node($strictProp->invoke($loader, $onOneLine, $takenBoth)),
            'an exhausted bucket still answers null (the loud-refusal backstop is unchanged)');
        // Same-span DIFFERENT-kind collision: the one-line function's span
        // hosts a function entry AND its inner if entry on one [L,L].
        $mixedKey = null;
        foreach ($spanHits as $k => $idxs) {
            $kinds = array_map(static fn (int $i): string => $flat[$i]['kind'], $idxs);
            if (count($idxs) > 1 && count(array_unique($kinds)) > 1) {
                $mixedKey = $k;
                break;
            }
        }
        self::assertNotNull($mixedKey, 'the one-line function must share its span with its if');
        [$mixA, $mixB] = $spanHits[$mixedKey];
        foreach ([$mixA, $mixB] as $mixI) {
            $b = $query($flat[$mixI]);
            self::assertSame($node($strictRef($b, [])), $node($strictProp->invoke($loader, $b, [])),
                "kind filter splits the mixed bucket at position $mixI");
        }

        // Production path at scale: a sampled sweep of unloaded blocks
        // resolves through the very findStrict the map now backs, while
        // the whole corpus still rides ONE walk.
        $served = [];
        foreach ($flat as $i => $e) {
            if ($i % 251 !== 0) {
                continue;
            }
            $b = $query($e);
            $b->unloadAst();
            $node_ = $loader->resolve($b);
            self::assertNotNull($node_);
            self::assertSame($e['node'], $node_, "resolve sample at entry $i lands on the indexed node");
            self::assertSame([$e['start'], $e['end']], [$b->range->start, $b->range->end]);
            $served[] = $node_;
        }
        self::assertSame(1, $loader->rebaseStats()['walks'],
            'thousands of entries and a sampled resolve sweep — still one whole-file walk');
    }

    /**
     * engine-S27 code shape (acceptance 2): the map-backed lookups must
     * STAY map-backed. Slicing the methods out of the class source with
     * reflection: neither findStrict nor scopeCandidates may iterate
     * `indexFor`'s full list per call anymore, the three derived maps
     * must be minted in the single writer (indexFor), and the maps'
     * docblocks must carry the finding token and cite the repo's
     * documented-by-design posture line for unbounded run-scoped memos
     * (the HtmlReporter "accepted cost by design" sentence — the plan
     * body requires the citation in this same step).
     */
    public function testLookupMapsReplaceThePerQueryListScansInShape(): void
    {
        $rc  = new \ReflectionClass(BlockAstLoader::class);
        $src = (string) file_get_contents((string) $rc->getFileName());
        $body = static function (string $method) use ($rc, $src): string {
            $m = $rc->getMethod($method);
            return implode("\n", array_slice(
                explode("\n", $src),
                $m->getStartLine() - 1,
                $m->getEndLine() - $m->getStartLine() + 1
            ));
        };
        $strict = $body('findStrict');
        $scope  = $body('scopeCandidates');
        self::assertStringNotContainsString('foreach ($this->indexFor(', $strict,
            'the per-query full-list scan must be gone from findStrict');
        self::assertStringNotContainsString('foreach ($this->indexFor(', $scope,
            'the per-query full-list scan must be gone from scopeCandidates');
        self::assertStringContainsString('$this->strictBySpan[', $strict, 'findStrict consults the span map');
        self::assertStringContainsString('$this->scopeAnyName[', $scope, 'scopeCandidates consults the family bucket');
        self::assertStringContainsString('$this->scopeFull[', $scope, 'scopeCandidates consults the full-key bucket');
        $indexFor = $body('indexFor');
        foreach (['strictBySpan', 'scopeAnyName', 'scopeFull'] as $map) {
            self::assertMatchesRegularExpression('/\$this->' . $map . '\[\$file\]\s*=/', $indexFor,
                "$map is minted by the single writer after the batched walk");
        }
        self::assertStringContainsString('PERF-OP-X01', $strict);
        self::assertStringContainsString('PERF-OP-X01', $scope);
        $docs = '';
        foreach (['strictBySpan', 'scopeAnyName', 'scopeFull'] as $prop) {
            $p = $rc->getProperty($prop);
            $p->setAccessible(true);
            $docs .= (string) $p->getDocComment();
            self::assertSame([], $p->getValue($this->loader()), "$prop starts empty until a walk mints it");
        }
        self::assertStringContainsString('HtmlReporter.php:117-119', $docs,
            'the memo-growth posture cites the documented-by-design authority');
        self::assertStringContainsString('accepted cost by design', $docs);
    }

    /**
     * once-S87 (DET-04/DET-07 scan half): the dedupe mechanics themselves,
     * pinned at the stage boundary with the census warnings they owe.
     *  - exact-duplicate roots (same disk path, any spelling) collapse
     *    BEFORE the walk, deterministically to the lexicographically-
     *    smallest configured spelling — so a shuffled argv cannot move a
     *    byte of downstream input;
     *  - DISTINCT-but-overlapping roots keep both scans (S28 binds
     *    per-directory layers per root) yet contribute each disk file
     *    exactly once, the representative being the first (sorted) literal;
     *  - a clean run stays silent, and the summary line reports post-
     *    collapse root counts ('scanning %d path(s)').
     */
    public function testDuplicateAndOverlappingRootsAreDedupedWithCensusWarnings(): void
    {
        $tree = $this->dir . '/s87roots';
        @mkdir($tree . '/Nested', 0o777, true);
        file_put_contents($tree . '/alpha.php', "<?php\n\nfunction alpha(int \$x): int\n{\n    return \$x;\n}\n");
        file_put_contents($tree . '/Nested/beta.php', "<?php\n\nfunction beta(int \$x): int\n{\n    return \$x + 1;\n}\n");

        $scan = function (array $paths): array {
            $config = new Config(
                paths: $paths, exclude: [], minBlockSize: 1,
                cacheDir: $this->dir . '/s87-rootscan-cache',
            );
            $state = new PipelineState($config);
            $out = new BufferedOutput();
            (new ScanningStage())->run($state, $out);
            return [$state->files, $out->fetch()];
        };

        [$singleFiles, $singleOut] = $scan([$tree]);
        self::assertCount(2, $singleFiles);
        self::assertStringNotContainsString('collapsed', $singleOut, 'a clean run stays silent');
        self::assertStringNotContainsString('overlapping', $singleOut);
        self::assertMatchesRegularExpression('/scanning 1 path\(s\) → 2 files/', $singleOut);

        // Spelling-variant duplicate root: both configured paths name one
        // disk directory; the walk runs once, on the smallest literal.
        [$dupFiles, $dupOut] = $scan([$tree . '/', $tree]);
        self::assertSame($singleFiles, $dupFiles, 'a duplicate root scans the identical file list');
        self::assertStringContainsString('1 duplicate root path(s) collapsed: 2 configured → 1 distinct', $dupOut);
        self::assertStringContainsString('scanning 1 path(s) → 2 files', $dupOut);

        // Legitimate nested overlap: the inner root still walks (its own
        // per-directory layer), but its shared file contributes once.
        [$overFiles, $overOut] = $scan([$tree, $tree . '/Nested']);
        self::assertSame($singleFiles, $overFiles, 'the overlapping root contributes no duplicate path');
        self::assertStringContainsString('1 overlapping root pair(s)', $overOut);
        self::assertStringContainsString('1 duplicate file path(s) collapsed by disk identity', $overOut);
        self::assertStringNotContainsString('duplicate root path(s) collapsed', $overOut);
        self::assertMatchesRegularExpression('/scanning 2 path\(s\) → 2 files/', $overOut);

        // Representative stability: reversing the configured order must not
        // move a single surviving path literal.
        [$revFiles, $revOut] = $scan([$tree . '/Nested', $tree]);
        self::assertSame($overFiles, $revFiles, 'root order never moves a surviving representative');
        self::assertStringContainsString('1 duplicate file path(s) collapsed by disk identity', $revOut);
    }

    /**
     * once-S87 fix-round-1 [r1 MEDIUM-1]: the representative-SELECTION arm
     * the r1 battery proved load-bearing but unpinned (mutant m4 — drop
     * `sort($spellings)` in ScanningStage — survived the whole suite).
     * The existing fence pins collapse root ORDER, and their duplicate
     * spellings (`$tree.'/'` vs `$tree`) normalize to one literal at emit,
     * so first-seen and lex-smallest pick the same survivor there — order
     * is NOT selection. The arm only bites for two DISTINGUISHABLE
     * spellings of one disk location, i.e. a symlink beside its target.
     * Pin: both argument orders through the REAL ScanningStage yield the
     * IDENTICAL file list, riding the lex-smallest spelling — with the
     * direction itself tested twice (pair A the link sorts smallest, pair
     * B the real dir does), so first-seen, last-seen and always-symlink
     * representatives all die here while order-collapse-only neuters
     * cannot masquerade as coverage.
     */
    public function testSymlinkVersusRealRootSpellingsCollapseToLexSmallestRepresentative(): void
    {
        $treeA = $this->dir . '/s87m1a-real';
        $linkA = $this->dir . '/s87m1a-alink';
        $treeB = $this->dir . '/s87m1b-breal';
        $linkB = $this->dir . '/s87m1b-zlink';
        foreach ([$treeA, $treeB] as $tree) {
            self::assertTrue(mkdir($tree . '/Nested', 0o777, true));
            file_put_contents($tree . '/alpha.php', "<?php\n\nfunction s87m1_alpha(int \$x): int\n{\n    return \$x;\n}\n");
            file_put_contents($tree . '/Nested/beta.php', "<?php\n\nfunction s87m1_beta(int \$x): int\n{\n    return \$x + 1;\n}\n");
        }
        if (!@symlink($treeA, $linkA)) {
            // Filesystem without symlink support (same guard as the S87
            // diskKey arm in AstSerializerTest): the selection arm is
            // unrepresentable here; skip loud, never silently pass.
            self::markTestSkipped('symlink() unavailable on this filesystem');
        }
        self::assertTrue(@symlink($treeB, $linkB), 'second symlink creation on the same fs');

        $scan = function (array $paths): array {
            $config = new Config(
                paths: $paths, exclude: [], minBlockSize: 1,
                cacheDir: $this->dir . '/s87m1-cache',
            );
            $state = new PipelineState($config);
            $out = new BufferedOutput();
            (new ScanningStage())->run($state, $out);
            return [$state->files, $out->fetch()];
        };

        // 's87m1a-alink' sorts BELOW 's87m1a-real': the link must be the
        // surviving spelling whatever the argument order.
        $expA = [$linkA . '/Nested/beta.php', $linkA . '/alpha.php'];
        [$linkFirstA, $outLinkFirstA] = $scan([$linkA, $treeA]);
        [$realFirstA, $outRealFirstA] = $scan([$treeA, $linkA]);
        self::assertSame($expA, $linkFirstA, 'lex-smallest (link) spelling rides the survivors');
        self::assertSame($linkFirstA, $realFirstA, 'link/real argument order cannot move the representative');
        self::assertStringContainsString('1 duplicate root path(s) collapsed', $outLinkFirstA);
        self::assertStringContainsString('1 duplicate root path(s) collapsed', $outRealFirstA);

        // 's87m1b-breal' sorts BELOW 's87m1b-zlink': the REAL dir survives —
        // selection follows the spelling, never the link-ness.
        $expB = [$treeB . '/Nested/beta.php', $treeB . '/alpha.php'];
        [$linkFirstB] = $scan([$linkB, $treeB]);
        [$realFirstB] = $scan([$treeB, $linkB]);
        self::assertSame($expB, $realFirstB, 'lex-smallest (real) spelling rides the survivors');
        self::assertSame($linkFirstB, $realFirstB, 'real/link argument order cannot move the representative');
    }

    /**
     * Every kind-'if' block in the file's CURRENT bytes, sorted by start,
     * built exactly like decoyMembers() so they share one positional
     * group key with the hand-built members.
     *
     * @return list<Block>
     */
    private function allIfBlocks(string $file, bool $unload = false): array
    {
        $stmts = (new AstParser())->parseFile($file) ?? [];
        $nodes = (new NodeFinder())->findInstanceOf($stmts, Node\Stmt\If_::class);
        usort($nodes, static fn (Node $a, Node $b): int => $a->getStartLine() <=> $b->getStartLine());
        $ns = null;
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_ && $stmt->name !== null) {
                $ns = $stmt->name->toString();
                break;
            }
        }
        $blocks = [];
        foreach ($nodes as $node) {
            $block = new Block($file, new LineRange($node->getStartLine(), $node->getEndLine()), 'if', $ns, null, null, $node);
            if ($unload) {
                $block->unloadAst();
            }
            $blocks[] = $block;
        }
        return $blocks;
    }

    /**
     * The eight leg-A members: two functions, three methods (two sharing
     * one declared name across classes), one if, one foreach and one
     * match — every block scanned with extractor-faithful scope fields.
     *
     * @return list<Block>
     */
    private function multiGroupMembers(string $file): array
    {
        return [
            $this->functionBlock($file, 'alpha'),
            $this->functionBlock($file, 'beta'),
            $this->blockOfKind($file, 'method', 'First', 1, 'gate'),
            $this->blockOfKind($file, 'method', 'First', 1, 'handle'),
            $this->blockOfKind($file, 'method', 'Second', 1, 'gate'),
            $this->blockOfKind($file, 'if', null, 1),
            $this->blockOfKind($file, 'foreach', null, 1),
            $this->blockOfKind($file, 'match', 'Second', 1),
        ];
    }

    /**
     * The nth block of one kind whose enclosing class is exactly $class
     * (null = top-level/function scope) and — when $name is given — whose
     * declared name matches, taken in file (pre-)order. Built with the
     * scope fields the extractor itself would stamp: namespace and class
     * come from the real tree position via a hand-rolled pre-order walk
     * (anonymous classes use the '<anonymous>' marker convention), so no
     * geometry is guessed.
     */
    private function blockOfKind(string $file, string $kind, ?string $class, int $nth, ?string $name = null): Block
    {
        $nodeClass = match ($kind) {
            'if'      => Node\Stmt\If_::class,
            'foreach' => Node\Stmt\Foreach_::class,
            'match'   => Node\Expr\Match_::class,
            'method'  => Node\Stmt\ClassMethod::class,
            default   => throw new \InvalidArgumentException("kind $kind unsupported"),
        };
        $stmts  = $this->parser->parseFile($file) ?? [];
        $picked = [];
        $walk   = static function (array $nodes, ?string $ns, ?string $enc) use (&$walk, $nodeClass, $class, $name, &$picked): void {
            foreach ($nodes as $node) {
                if (!$node instanceof Node) {
                    continue;
                }
                $curNs  = $ns;
                $curEnc = $enc;
                if ($node instanceof Node\Stmt\Namespace_) {
                    $curNs = $node->name?->toString();
                } elseif ($node instanceof Node\Stmt\ClassLike) {
                    $curEnc = $node->name?->toString() ?? '<anonymous>';
                } elseif ($node instanceof $nodeClass) {
                    $named = $node instanceof Node\Stmt\ClassMethod ? $node->name->toString() : null;
                    if ($curEnc === $class && ($name === null || $named === $name)) {
                        $picked[] = [$node, $curNs];
                    }
                }
                foreach ($node->getSubNodeNames() as $prop) {
                    $child = $node->{$prop};
                    if (is_array($child)) {
                        $walk($child, $curNs, $curEnc);
                    } elseif ($child instanceof Node) {
                        $walk([$child], $curNs, $curEnc);
                    }
                }
            }
        };
        $walk($stmts, null, null);
        self::assertGreaterThanOrEqual($nth, count($picked), "fixture must hold at least $nth $kind block(s) in scope");
        [$node, $ns] = $picked[$nth - 1];
        return new Block($file, new LineRange($node->getStartLine(), $node->getEndLine()),
            $kind, $ns, $class, $name, $node);
    }

    private static function transposedGuardsOrig(): string
    {
        return <<<'PHP'
            <?php

            namespace TH2;

            $v = 7;
            $out = 0;
            if ($v > 0) {
                $out += strlen('ALPHA1');
                $out += strlen('ALPHA2');
            }
            if ($v < 0) {
                $out += strlen('ONER1');
                $out += strlen('ONER2');
            }
            echo $out;
            PHP;
    }

    private static function transposedGuardsSwapped(): string
    {
        return <<<'PHP'
            <?php

            namespace TH2;

            $v = 7;
            $out = 0;
            if ($v < 0) {
                $out += strlen('ONER1');
                $out += strlen('ONER2');
            }
            if ($v > 0) {
                $out += strlen('ALPHA1');
                $out += strlen('ALPHA2');
            }
            echo $out;
            PHP;
    }

    private static function crossScopeOrig(): string
    {
        return <<<'PHP'
            <?php

            namespace TH3;

            $x = 3;
            $out = 0;
            if ($x > 0) { echo 'keep1'; }

            if ($x > 1) { $out .= 'move2'; }

            function wrap(float $f): float
            {
                $y = $f;
                if ($x > 2) { $out[] = 'move3'; }
                return $y;
            }
            PHP;
    }

    private static function crossScopeSwapped(): string
    {
        return <<<'PHP'
            <?php

            namespace TH3;

            $x = 3;
            $out = 0;
            if ($x > 0) { echo 'keep1'; }

            if ($x > 2) { $out[] = 'move3'; }

            function wrap(float $f): float
            {
                $y = $f;
                if ($x > 1) { $out .= 'move2'; }
                return $y;
            }
            PHP;
    }

    private static function sameClassPermuteOrig(): string
    {
        return <<<'PHP'
            <?php

            namespace TH4;

            $x = 1;
            $out = 0;
            if ($x > 0) { $out += 1; }

            if ($x > 1) { $out += 2; }
            echo $out;
            PHP;
    }

    private static function sameClassPermuteSwapped(): string
    {
        return <<<'PHP'
            <?php

            namespace TH4;

            $x = 1;
            $out = 0;
            if ($x > 1) { $out += 1; }

            if ($x > 0) { $out += 2; }
            echo $out;
            PHP;
    }

    private static function corpswpFile1(): string
    {
        return <<<'PHP'
            <?php
            $v = (int)($argv[1] ?? 0);
            $out = 0;
            if ($v > 0) {
                $out += strlen('ALPHA1');
                $out += strlen('ALPHA2');
                $out += strlen('ALPHA3');
                $out += substr('ALPHA45', 1, 2) === 'LP' ? 1 : 0;
                $out += implode(',', ['ALPa', 'ALPb']) === 'ALPa,ALPb' ? 2 : 0;
            }
            if ($v < 0) {
                $out += strlen('ONER1');
                $out += strlen('ONER2');
                $out += strlen('ONER3');
                $out += substr('ONER45', 0, 3) === 'ONE' ? 1 : 0;
                $out += array_sum([5, 6, 7]) === 18 ? 2 : 0;
            }
            echo $out;
            PHP;
    }

    private static function corpswpFile2(): string
    {
        return self::corpswpFile1();
    }

    private static function corpswpFile1Swapped(): string
    {
        return <<<'PHP'
            <?php
            $v = (int)($argv[1] ?? 0);
            $out = 0;
            if ($v < 0) {
                $out += strlen('ONER1');
                $out += strlen('ONER2');
                $out += strlen('ONER3');
                $out += substr('ONER45', 0, 3) === 'ONE' ? 1 : 0;
                $out += array_sum([5, 6, 7]) === 18 ? 2 : 0;
            }
            if ($v > 0) {
                $out += strlen('ALPHA1');
                $out += strlen('ALPHA2');
                $out += strlen('ALPHA3');
                $out += substr('ALPHA45', 1, 2) === 'LP' ? 1 : 0;
                $out += implode(',', ['ALPa', 'ALPb']) === 'ALPa,ALPb' ? 2 : 0;
            }
            echo $out;
            PHP;
    }

    // ---------------------------------------------------------------- glue

    private function loader(): BlockAstLoader
    {
        return new BlockAstLoader(new AstCache($this->dir . '/astcache'), $this->parser);
    }

    /**
     * The two list-assign members of decoyGeometry (identified by their
     * `$x > 4` condition), with optional stale hint overrides.
     *
     * @param list<array{0:int,1:int}>|null $hints
     * @return list<Block>
     */
    private function decoyMembers(string $file, ?array $hints = null): array
    {
        $stmts = $this->parser->parseFile($file) ?? [];
        $ns    = $stmts[0] instanceof Node\Stmt\Namespace_ ? $stmts[0]->name?->toString() : null;
        $ifs   = (new NodeFinder())->find(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\If_
                && $n->cond instanceof Greater
                && $n->cond->right instanceof LNumber
                && $n->cond->right->value === 4
        );
        self::assertGreaterThanOrEqual(1, count($ifs));
        $out = [];
        foreach ($ifs as $i => $node) {
            $hint = $hints[$i] ?? [$node->getStartLine(), $node->getEndLine()];
            $out[] = new Block($file, new LineRange($hint[0], $hint[1]),
                'if', $ns, null, null, $node);
        }
        return $out;
    }

    /**
     * Member-block shells for a file whose live bytes no longer contain
     * them (ghost leg): hints only, carrier is a throwaway Nop.
     *
     * @param list<array{0:int,1:int}> $hints
     * @return list<Block>
     */
    private function decoyMembersFreshNoParse(string $file, array $hints): array
    {
        $out = [];
        foreach ($hints as [$s, $e]) {
            $out[] = new Block($file, new LineRange($s, $e), 'if', 'F1Land', null, null, new Node\Stmt\Nop());
        }
        return $out;
    }

    private function loaderWithConfig(string $file): BlockAstLoader
    {
        return new BlockAstLoader(
            new AstCache($this->dir . '/astcache'),
            $this->parser,
            Config::defaults([$file]),
        );
    }

    /**
     * Mint real structuralHashes through the SAME public recipe the
     * preprocessor uses (SSOT: PreprocessWorker.php:88-193) so the
     * loader's content gate binds against genuine values.
     *
     * @param Block ...$blocks blocks whose AST is still loaded
     */
    private function mintHashes(string $file, Block ...$blocks): void
    {
        $cfg  = Config::defaults([$file])->effectiveFor($file);
        $dbRegistry = ($cfg->dbSymbolsMethods === [] && $cfg->dbSymbolsFunctions === [])
            ? null
            : new DbOpRegistry(
                customMethodOps: $cfg->dbSymbolsMethods,
                customFunctionOps: $cfg->dbSymbolsFunctions,
            );
        $norm   = new Normalizer(
            mode: $cfg->normalizationMode,
            plugins: null,
            dbAware: $cfg->dbAware,
            dbOpRegistry: $dbRegistry,
            trinityCollapse: $cfg->trinityCollapse,
            lowMemory: false,
            nodePool: null,
        );
        $hasher = new SubtreeHasher();
        foreach ($blocks as $b) {
            $probe = new Block(
                $b->file, $b->range, $b->kind, $b->namespace, $b->class, $b->name,
                $b->ast ?? new Node\Stmt\Nop(),
            );
            $norm->normalize($probe);
            $b->structuralHash = $hasher->hash($probe->canonical);
        }
    }


    private function write(string $name, string $src): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $src);
        return $path;
    }

    /** Insert $n comment lines right after the `<?php` header line. */
    private function insertAfterOpen(string $file, int $n): void
    {
        $lines = explode("\n", (string) file_get_contents($file));
        $pad   = [];
        for ($i = 0; $i < $n; $i++) {
            $pad[] = '// drift ' . $i;
        }
        array_splice($lines, 1, 0, $pad);
        file_put_contents($file, implode("\n", $lines));
    }

    /** Delete $count lines starting at 1-based line $first. */
    private function deleteFileLines(string $file, int $first, int $count): void
    {
        $lines = explode("\n", (string) file_get_contents($file));
        array_splice($lines, $first - 1, $count);
        file_put_contents($file, implode("\n", $lines));
    }

    /**
     * Blocks whose class field carries the extractor's anonymous marker
     * (BlockExtractor.php:101 stores '<anonymous>' for anonymous classes).
     *
     * @return list<Block> every if-block in the file, in file order
     */
    private function anonymousIfBlocks(string $file): array
    {
        $stmts = $this->parser->parseFile($file) ?? [];
        $ns    = $stmts[0] instanceof Node\Stmt\Namespace_ ? $stmts[0]->name?->toString() : null;
        $ifs   = (new NodeFinder())->find(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\If_
        );
        $blocks = [];
        foreach ($ifs as $i) {
            $blocks[] = new Block($file, new LineRange($i->getStartLine(), $i->getEndLine()),
                'if', $ns, '<anonymous>', null, $i);
        }
        return $blocks;
    }

    /** @return list<Block> function-kind blocks (name, range) */
    private function functionBlock(string $file, string $name): Block
    {
        $stmts = $this->parser->parseFile($file) ?? [];
        $fn    = (new NodeFinder())->findFirst(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\Function_ && (string) $n->name === $name
        );
        self::assertInstanceOf(Node\Stmt\Function_::class, $fn);
        $ns = $stmts[0] instanceof Node\Stmt\Namespace_ ? $stmts[0]->name?->toString() : null;
        return new Block($file, new LineRange($fn->getStartLine(), $fn->getEndLine()),
            'function', $ns, null, $name, $fn);
    }

    /** @return array{0:Block,1:Block} the two twin-if blocks, in file order, AST loaded */
    private function ifBlocks(string $file): array
    {
        $stmts = $this->parser->parseFile($file) ?? [];
        $ns    = $stmts[0] instanceof Node\Stmt\Namespace_ ? $stmts[0]->name?->toString() : null;
        $ifs   = (new NodeFinder())->find(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\If_
        );
        self::assertCount(2, $ifs);
        $blocks = [];
        foreach ($ifs as $i) {
            $blocks[] = new Block($file, new LineRange($i->getStartLine(), $i->getEndLine()),
                'if', $ns, 'TwinHost', null, $i);
        }
        return $blocks;
    }

    /**
     * Unloaded if-blocks hinted at $hints (default: current live
     * positions) — fresh objects, so each scenario runs on a clean
     * claim ledger.
     *
     * @param list<array{0:int,1:int}>|null $hints
     * @return array{0:Block,1:Block}
     */
    private function freshIfPair(string $file, ?array $hints = null): array
    {
        return $this->ifPairBlocks($file, $hints, unload: true);
    }

    /**
     * @param list<array{0:int,1:int}>|null $hints
     * @return array{0:Block,1:Block}
     */
    private function ifPairBlocks(string $file, ?array $hints = null, bool $unload = true): array
    {
        [$a, $b] = $this->ifBlocks($file);
        $out = [];
        foreach ([$a, $b] as $i => $block) {
            $hint = $hints[$i] ?? [$block->range->start, $block->range->end];
            $fresh = new Block($file, new LineRange($hint[0], $hint[1]),
                'if', $block->namespace, $block->class, null, $block->ast ?? new Node\Stmt\Nop());
            if ($unload) {
                $fresh->unloadAst();
            }
            $out[] = $fresh;
        }
        /** @var array{0:Block,1:Block} $out */
        return $out;
    }

    private function ifBlockIn(string $file, string $class, int $nth): Block
    {
        $stmts = $this->parser->parseFile($file) ?? [];
        $ns    = $stmts[0] instanceof Node\Stmt\Namespace_ ? $stmts[0]->name?->toString() : null;
        $want  = null;
        $classNode = (new NodeFinder())->findFirst(
            $stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\Class_ && (string) $n->name === $class
        );
        self::assertNotNull($classNode, "class $class must exist in fixture");
        /** @var Node\Stmt\Class_ $classNode */
        foreach ($classNode->getMethods() as $m) {
            $found = (new NodeFinder())->find(
                $m->getStmts(),
                static fn (Node $n): bool => $n instanceof Node\Stmt\If_
            );
            if ($found !== []) {
                $want = $found[$nth - 1] ?? null;
                break;
            }
        }
        self::assertNotNull($want);
        return new Block($file, new LineRange($want->getStartLine(), $want->getEndLine()),
            'if', $ns, $class, null, $want);
    }

    /** @return list<array{0:int,1:int}> all if-block [start,end] pairs in order */
    private function ifRanges(string $file, ?string $classFilter = null): array
    {
        $stmts = $this->parser->parseFile($file) ?? [];
        if ($classFilter !== null) {
            $cls = (new NodeFinder())->findFirst(
                $stmts,
                static fn (Node $n): bool => $n instanceof Node\Stmt\Class_ && (string) $n->name === $classFilter
            );
            self::assertNotNull($cls);
            $stmts = [$cls];
        }
        $out = [];
        foreach ((new NodeFinder())->find($stmts,
            static fn (Node $n): bool => $n instanceof Node\Stmt\If_) as $i) {
            $out[] = [$i->getStartLine(), $i->getEndLine()];
        }
        return $out;
    }

    // ----------------------------------------------------------- fixtures

    private static function oneFunction(): string
    {
        return <<<'PHP'
            <?php

            namespace TwinLand;

            function measure_alpha(array $rows): float
            {
                $sum = 0.0;
                foreach ($rows as $r) {
                    $sum += $r;
                }
                return $sum;
            }
            PHP;
    }

    private static function anonymousTwinIfs(): string
    {
        // Two anonymous classes (Block::$class = '<anonymous>' by the
        // extractor's marker convention), one structurally identical
        // if-block each — the exact shape of this loader's own visitor
        // pairs that a warm src/ replay exercises.
        return <<<'PHP'
            <?php

            namespace TwinLand;

            final class Host
            {
                public function run(): int
                {
                    $a = (new class {
                        public function gate(int $x): int
                        {
                            if ($x > 1) {
                                $x += 1;
                            }
                            return $x;
                        }
                    })->gate(1);
                    $b = (new class {
                        public function gate(int $x): int
                        {
                            if ($x > 2) {
                                $x += 2;
                            }
                            return $x;
                        }
                    })->gate(2);
                    return $a + $b;
                }
            }
            PHP;
    }

    private static function twoTwinIfs(): string
    {
        return <<<'PHP'
            <?php

            namespace TwinLand;

            class TwinHost
            {
                public function gate(int $x): int
                {
                    if ($x > 1) {
                        $x += 1;
                    }

                    if ($x > 2) {
                        $x += 2;
                    }
                    return $x;
                }
            }
            PHP;
    }

    /** if #1 at lines 23-25, if #2 at 30-32; 15 deletable fillers at 8-22. */
    private static function twinIfsWithTopFillers(): string
    {
        $fillers = '';
        for ($i = 1; $i <= 15; $i++) {
            $fillers .= sprintf("        // f%02d\n", $i);
        }
        $gap = '';
        for ($i = 1; $i <= 4; $i++) {
            $gap .= sprintf("            // g%02d\n", $i);
        }
        return "<?php\n\nnamespace TwinLand;\n\nclass TwinHost\n{\n"
            . "    public function gate(int \$x): int {\n"
            . $fillers
            . "        if (\$x > 1) {\n            \$x += 1;\n        }\n"
            . $gap
            . "        if (\$x > 2) {\n            \$x += 2;\n        }\n"
            . "        return \$x;\n    }\n}\n";
    }

    private static function splitScopeIfs(): string
    {
        return <<<'PHP'
            <?php

            namespace TwinLand;

            class Upper
            {
                public function gate(int $x): int
                {
                    if ($x > 1) {
                        $x += 1;
                    }
                    return $x;
                }
            }

            class Lower
            {
                public function gate(int $x): int
                {
                    if ($x > 9) {
                        if ($x > 10) {
                            $x += 3;
                        }
                    }
                    return $x;
                }
            }
            PHP;
    }

    /** if #1 at lines 16-18, if #2 at 24-26; 8 deletable fillers at 8-15. */
    private static function vector2Geometry(): string
    {
        $deleteme = '';
        for ($i = 1; $i <= 8; $i++) {
            $deleteme .= sprintf("        // dm%02d\n", $i);
        }
        $gap = '';
        for ($i = 1; $i <= 5; $i++) {
            $gap .= sprintf("            // gp%02d\n", $i);
        }
        return "<?php\n\nnamespace TwinLand;\n\nclass TwinHost\n{\n"
            . "    public function gate(int \$x): int {\n"
            . $deleteme
            . "        if (\$x > 1) {\n            \$x += 1;\n        }\n"
            . $gap
            . "        if (\$x > 2) {\n            \$x += 2;\n        }\n"
            . "        return \$x;\n    }\n}\n";
    }

    /**
     * twinIfsWithTopFillers geometry whose second body is a CALL, not an
     * increment — aggressive normalization folds literals but never
     * statement kinds, so these twins are genuinely different content
     * (asserted in-test).
     */
    private static function distinctContentTwins(): string
    {
        $fillers = '';
        for ($i = 1; $i <= 15; $i++) {
            $fillers .= sprintf("        // f%02d\n", $i);
        }
        $gap = '';
        for ($i = 1; $i <= 4; $i++) {
            $gap .= sprintf("            // g%02d\n", $i);
        }
        return "<?php\n\nnamespace TwinLand;\n\nclass TwinHost\n{\n"
            . "    public function gate(int \$x): int {\n"
            . $fillers
            . "        if (\$x > 1) {\n            \$x += 1;\n        }\n"
            . $gap
            . "        if (\$x > 1) {\n            \$x = min(\$x, 1);\n        }\n"
            . "        return \$x;\n    }\n}\n";
    }

    /** vector2Geometry with a structure-different stranger body. */
    private static function imposterGeometry(): string
    {
        $deleteme = '';
        for ($i = 1; $i <= 8; $i++) {
            $deleteme .= sprintf("        // dm%02d\n", $i);
        }
        $gap = '';
        for ($i = 1; $i <= 5; $i++) {
            $gap .= sprintf("            // gp%02d\n", $i);
        }
        return "<?php\n\nnamespace TwinLand;\n\nclass TwinHost\n{\n"
            . "    public function gate(int \$x): int {\n"
            . $deleteme
            . "        if (\$x > 1) {\n            \$x += 1;\n        }\n"
            . $gap
            . "        if (\$x > 1) {\n            \$x = min(\$x, 1);\n        }\n"
            . "        return \$x;\n    }\n}\n";
    }

    /**
     * Reviewer fork5 shape in function scope: two identical 4-line
     * list-assign members (class = one content value) with 4-line
     * echo decoys interleaved (lines 20-23 and 28-31) — same kind, same
     * scope, different content. Member geometry: 16-19 and 24-27.
     */
    private static function decoyGeometry(): string
    {
        $fillers = '';
        for ($i = 1; $i <= 10; $i++) {
            $fillers .= sprintf("    // f%02d\n", $i);
        }
        $member = "    if (\$x > 4) {\n        \$a = \$x * 2;\n        \$b = [\$a, \$x + 1];\n    }\n";
        return "<?php\n\nnamespace F1Land;\n\nfunction twin_gate(int \$x): int {\n"
            . $fillers
            . $member
            . "    if (\$x > 5) {\n        echo 'd1';\n        \$junk = 1;\n    }\n"
            . $member
            . "    if (\$x > 6) {\n        echo 'd2';\n        \$junk = 2;\n    }\n"
            . "    return \$x;\n}\n";
    }

    /**
     * Leg-A multi-group geometry: nine extractable blocks in one file —
     * two functions, three methods (First::gate and Second::gate share a
     * declared name across classes, so only the group key's class leg
     * keeps them apart), one if, two foreach loops and one match. Eight
     * of them serve as the leg-A members. Every kind here is a kindOf
     * arm, so the batched index must serve all groups from one walk.
     */
    private static function multiGroupFile(): string
    {
        return <<<'PHP'
            <?php

            namespace MultiLand;

            function alpha(array $rows): float
            {
                $sum = 0.0;
                foreach ($rows as $r) {
                    $sum += $r;
                }
                return $sum;
            }

            function beta(int $x): int
            {
                if ($x > 1) {
                    $x += 1;
                }
                return $x;
            }

            class First
            {
                public function gate(int $x): int
                {
                    return $x;
                }

                public function handle(array $a): int
                {
                    $c = 0;
                    foreach ($a as $v) {
                        $c += $v;
                    }
                    return $c;
                }
            }

            class Second
            {
                public function gate(int $y): int
                {
                    $z = match (true) {
                        $y > 5 => 1,
                        default => 0,
                    };
                    return $z;
                }
            }
            PHP;
    }

    /**
     * Scope-split geometry for the pool-scope pin: Alpha's if is the
     * member's truth at [9,11]; Beta's identical-shape if sits at
     * [20,22], deliberately NEARER the member's stale hint [17,20] than
     * the truth is, so only the class filter keeps the stranger out of
     * the re-anchor pool.
     */
    private static function scopeSplitNearHint(): string
    {
        return <<<'PHP'
            <?php

            namespace SG;

            class Alpha
            {
                public function a(int $x): int
                {
                    if ($x > 1) {
                        $x += 1;
                    }
                    return $x;
                }
            }

            class Beta
            {
                public function b(int $x): int
                {
                    if ($x > 3) {
                        $x += 3;
                    }
                    return $x;
                }
            }
            PHP;
    }

    /**
     * Synthetic 3k-entry corpus for the engine-S27 equality harness:
     * 1500 probe functions each carrying one multi-line if (3000 plain
     * entries), one named class with one method (2 more), a compact
     * if/else-if one-liner INSIDE the method whose TWO If_ nodes share
     * one span (the engine-040 nesting shape, entries 3-4), and a
     * one-line function that shares its [L,L] span with its own if
     * (the same-span different-kind collision, entries 5-6). 3006
     * servable entries in walk order.
     */
    private static function threeKCorpus(): string
    {
        $src  = "<?php\n\nnamespace K3;\n\nclass Nest\n{\n    public function gate(int \$x): int\n    {\n";
        $src .= "        if (\$x > 1) { \$x += 1; } else if (\$x > 2) { \$x = min(\$x, 2); } else { \$x += 3; };\n";
        $src .= "        return \$x;\n    }\n}\n\n";
        $src .= "function short_b(int \$x): int { if (\$x > 0) { return 1; } else { return 2; } }\n\n";
        for ($i = 0; $i < 1500; $i++) {
            $src .= sprintf(
                "function probe_%04d(int \$x): int\n{\n    if (\$x > %d) {\n        return 1;\n    }\n    return 0;\n}\n\n",
                $i,
                $i
            );
        }
        return $src;
    }

    /**
     * The Php7.php:1635 shape as a mini-fixture: two content-identical
     * compact if/else-if/else one-liners inside one class method. Line
     * 18 hosts TWO If_ nodes on the same [18,18] span (the chain and
     * its nested else-if); line 20 is the content-twin decoy pair a
     * span-shadowed inner member silently fell onto before engine-040
     * half A (20 = 18 + one blank line).
     */
    private static function compactElseIfChain(): string
    {
        $fillers = '';
        for ($i = 1; $i <= 10; $i++) {
            $fillers .= sprintf("        // f%02d\n", $i);
        }
        $chain = "        if (\$x > 1) { \$x += 1; } else if (\$x > 2) { \$x = min(\$x, 2); } else { \$x += 3; };\n";
        return "<?php\n\nnamespace OL1;\n\nclass CompactHost\n{\n"
            . "    public function gate(int \$x): int {\n"
            . $fillers
            . $chain
            . "\n"
            . $chain
            . "        return \$x;\n    }\n}\n";
    }
}
