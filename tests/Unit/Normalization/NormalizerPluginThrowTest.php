<?php

declare(strict_types=1);

namespace Phpdup\Tests\Unit\Normalization;

use PhpParser\Node;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Normalization\NormalizationPlugin;
use Phpdup\Normalization\Normalizer;
use Phpdup\Normalization\PluginRegistry;
use Phpdup\Parsing\AstParser;
use PHPUnit\Framework\TestCase;

/**
 * once-S69 pins (php-dup-finder-once-140): plugin normalization is
 * contained per plugin inside CanonicalizingVisitor::runPlugins — a
 * throwing user plugin must never kill the run. Before this fix the
 * loop called visit() bare, so any throw propagated: inside the worker
 * it was caught only at the per-file boundary (the whole file degraded
 * to an error row), and on the BlockAstLoader.php:674 lazy-reload leg
 * NOTHING caught it — the run died exit 255.
 *
 * The pins here are the contract halves the fix actually delivers:
 *  - containment (every mode, run completes, canonical still minted);
 *  - inert-thrower identity (a plugin that throws before mutating
 *    normalizes byte-identically to a pluginless run — determinism
 *    between the mint leg and the reload leg depends on exactly this);
 *  - colleague survival (a throw quarantines ONLY the throwing plugin
 *    for the rest of that call);
 *  - per-call re-arm, content-deterministic degradation (stateless by
 *    node shape ⇒ repeated normalize() of the same AST yields the same
 *    hash even when the plugin throws mid-way);
 *  - the skip-note memo (one line per plugin per instance, first reason
 *    kept, FQCN named — the payload the scan-notes seam carries).
 */
final class NormalizerPluginThrowTest extends TestCase
{
    private const CODE = '<?php function sample($a) { first($a); boom($a); second($a); }';

    protected function setUp(): void
    {
        NodeCountingPlugin::$nodes = 0;
    }

    public function test_pure_thrower_is_contained_and_the_run_completes(): void
    {
        $block = $this->block();
        $normalizer = new Normalizer('strict', PluginRegistry::fromClassNames([AlwaysThrowPlugin::class]));

        $normalizer->normalize($block); // pre-fix: RuntimeException escapes -> rc-255

        self::assertNotNull($block->canonical, 'the canonical form must still be minted');
    }

    public function test_pure_thrower_renders_the_canonical_byte_identical_to_no_plugins(): void
    {
        // The inert-thrower law behind fork/reload determinism: a plugin
        // that refuses before mutating changes nothing, so a run with it
        // registered hashes EXACTLY like a run without it — the structural
        // hashes minted in workers stay reproducible on the reload leg.
        $withThrower = $this->canonicalHash('strict', PluginRegistry::fromClassNames([AlwaysThrowPlugin::class]));
        $pluginless  = $this->canonicalHash('strict', null);

        self::assertSame($pluginless, $withThrower);
    }

    public function test_skip_note_names_the_plugin_and_the_reason_once_per_instance(): void
    {
        $normalizer = new Normalizer('strict', PluginRegistry::fromClassNames([AlwaysThrowPlugin::class]));
        $normalizer->normalize($this->block());
        $normalizer->normalize($this->block()); // second call, same memoised reason
        $notes = $normalizer->pluginSkipNotes();

        self::assertCount(1, $notes, 'one note per plugin regardless of call count');
        self::assertStringContainsString(AlwaysThrowPlugin::class, $notes[0]);
        self::assertStringContainsString('poison: refuses every node', $notes[0]);
        self::assertStringNotContainsString("\n", $notes[0], 'the note is single-line (scan-notes carrier law)');
    }

    public function test_a_throwing_plugin_quarantines_only_itself(): void
    {
        // Registration order [counter, thrower]: the counter must visit
        // EVERY node despite its colleague throwing at the first one —
        // the containment is per plugin, not per loop.
        $counterFirst = new Normalizer('strict', PluginRegistry::fromClassNames([
            NodeCountingPlugin::class,
            AlwaysThrowPlugin::class,
        ]));
        $counterFirst->normalize($this->block());
        $withThrower = NodeCountingPlugin::$nodes;

        NodeCountingPlugin::$nodes = 0;
        $alone = new Normalizer('strict', PluginRegistry::fromClassNames([NodeCountingPlugin::class]));
        $alone->normalize($this->block());

        self::assertGreaterThan(0, $withThrower);
        self::assertSame(NodeCountingPlugin::$nodes, $withThrower,
            'the surviving plugin sees exactly the node count it sees alone (the throw never truncated the loop)');
    }

    public function test_mid_way_thrower_degrades_content_deterministically_per_call(): void
    {
        // Stateless-by-node-shape plugin: renames first() then throws at
        // boom(). The quarantine lasts only for the rest of THAT call, so
        // every normalize() replays identically — same effect, same death
        // point, same hash — while the note stays at one per instance.
        $normalizer = new Normalizer('strict', PluginRegistry::fromClassNames([BoomThrowsPlugin::class]));

        $blockA = $this->block();
        $normalizer->normalize($blockA);
        $hashA = (new SubtreeHasher())->hash($blockA->canonical);

        $blockB = $this->block();
        $normalizer->normalize($blockB);
        $hashB = (new SubtreeHasher())->hash($blockB->canonical);

        self::assertSame($hashA, $hashB, 'the degraded canonical form is deterministic across calls');
        self::assertNotSame(
            $this->canonicalHash('strict', null),
            $hashA,
            'the pre-throw mutation survives — the skip note discloses a degraded pass, not a clean one',
        );
        self::assertCount(1, $normalizer->pluginSkipNotes());
        self::assertStringContainsString('refuses boom()', $normalizer->pluginSkipNotes()[0]);
    }

    public function test_containment_holds_in_every_mode(): void
    {
        // once-029 made plugins run in all three modes; the containment
        // had to land on the one shared loop, so it covers strict/default
        // exactly as it covers aggressive.
        foreach (['strict', 'default', 'aggressive'] as $mode) {
            $block = $this->block();
            $normalizer = new Normalizer($mode, PluginRegistry::fromClassNames([AlwaysThrowPlugin::class]));

            $normalizer->normalize($block);

            self::assertNotNull($block->canonical, "canonical minted under {$mode} despite the throw");
            self::assertCount(1, $normalizer->pluginSkipNotes(), "skip note minted under {$mode}");
        }
    }

    private function block(): Block
    {
        $stmts = (new AstParser())->parseCode(self::CODE);
        self::assertIsArray($stmts);
        $blocks = (new BlockExtractor(minSize: 1))->extract('test.php', $stmts);
        self::assertNotEmpty($blocks);
        return $blocks[0];
    }

    private function canonicalHash(string $mode, ?PluginRegistry $registry): string
    {
        $block = $this->block();
        (new Normalizer($mode, $registry))->normalize($block);
        return (new SubtreeHasher())->hash($block->canonical);
    }
}

/**
 * @internal test fixture — the finding's failure class: a plugin that
 * refuses everything, throwing before it can mutate (inert half of the
 * determinism law).
 */
final class AlwaysThrowPlugin implements NormalizationPlugin
{
    public function visit(Node $node, string $mode): void
    {
        throw new \RuntimeException('poison: refuses every node');
    }
}

/**
 * @internal test fixture — counts every node handed to it.
 */
final class NodeCountingPlugin implements NormalizationPlugin
{
    public static int $nodes = 0;

    public function visit(Node $node, string $mode): void
    {
        self::$nodes++;
    }
}

/**
 * @internal test fixture — renames the first() call, then throws on
 * boom(); behaviour keys on node shape, never instance state, so each
 * traversal replays identically.
 */
final class BoomThrowsPlugin implements NormalizationPlugin
{
    public function visit(Node $node, string $mode): void
    {
        if (!$node instanceof Node\Expr\FuncCall || !$node->name instanceof Node\Name) {
            return;
        }
        $name = $node->name->toLowerString();
        if ($name === 'first') {
            $node->name = new Node\Name('__WIT__');
            return;
        }
        if ($name === 'boom') {
            throw new \RuntimeException('poison: refuses boom()');
        }
    }
}
