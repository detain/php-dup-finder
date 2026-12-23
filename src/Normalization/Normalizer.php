<?php
declare(strict_types=1);

namespace Phpdup\Normalization;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use Phpdup\Extraction\Block;
use Phpdup\Parsing\CacheBlob;
use Phpdup\Util\CanonicalNodePool;

/**
 * Rewrites a Block's AST into a canonical form for hashing/clustering.
 *
 * Three orthogonal canonicalizations, each toggled by mode:
 *
 *   1. Identifier canonicalization. Local variables and parameters are
 *      renamed to $__V0, $__V1, … in first-occurrence order. Two
 *      structurally identical functions whose only difference is local
 *      variable names produce identical canonical ASTs. Declarations
 *      and uses run through one handler (the traverser visits a Param's
 *      Variable child, so a Param-side rename would take a second
 *      slot — engine-055), and a token is never dealt to a name some
 *      user variable of the block literally carries ($__V0 cannot
 *      alias the generated space).
 *
 *   2. Literal canonicalization. Scalar literals (string/int/float) are
 *      replaced by typed sentinel values: "__STR", 0, 0.0. The original
 *      values are preserved on the *original* AST so anti-unification
 *      can recover them.
 *
 *   3. Name canonicalization (aggressive only). Function names, method
 *      names, property names, and class names in `new X(…)`/`X::foo(…)`
 *      are replaced by NAME-STAMPED sentinels like `__CALL_send`,
 *      `__PROP_total`, `__CLASS_Repo`. The stamp is injective on the
 *      original name (not a first-occurrence ordinal), so shared
 *      framework vocabularies — two `->where()->update()` SQL-builders
 *      — still canonicalize to byte-identical streams, while a pair
 *      that only agrees after permuting names across branch roles
 *      cannot (engine-002: the ordinal scheme re-dealt isomorphic maps
 *      for branch-role-swapped code and lied "EXACT" about it).
 *      Cross-vocabulary shape twins drop from the exact tier to the
 *      near-duplicate tiers, where Util\IdentifierIds folds both
 *      ordinal and stamped tokens in lockstep, preserving their
 *      structural similarity.
 *
 * Modes:
 *   strict      — only #1. Declaration names, match/switch shapes,
 *                 literals and everything else stay exactly as written.
 *                 (engine-036 closed two leaks that broke this promise:
 *                 an ungated Match_/Switch_ fold into a shared
 *                 __MATCH__ sentinel, and a __FN declaration wipe that
 *                 ran ahead of the strict bail-out.)
 *   default     — #1 + #2, plus the match/switch fold (a cross-parity
 *                 near-dup heuristic, never active under strict; since
 *                 engine-S07 the switch side first drops its trailing
 *                 bare break/continue terminator and unwraps lone-
 *                 expression case bodies before arm wrapping)
 *   aggressive  — #1 + #2 + #3   (default for the tool)
 *
 * The original AST is not mutated; the canonical AST lives at
 * Block::canonical and is a deep clone.
 */
final class Normalizer
{
    public function __construct(
        private readonly string $mode = 'aggressive',
        private readonly ?PluginRegistry $plugins = null,
        private readonly bool $dbAware = false,
        private readonly ?DbOpRegistry $dbOpRegistry = null,
        private readonly bool $trinityCollapse = false,
        private readonly bool $lowMemory = false,
        private readonly ?CanonicalNodePool $nodePool = null,
    ) {
    }

    /**
     * Plugins this instance has already seen throw, first reason each
     * (FQCN => one-line reason). Collected from every normalize() call
     * (once-S69, php-dup-finder-once-140); consumed through
     * {@see self::pluginSkipNotes()} by the run layer — the
     * collect-in-class, surface-elsewhere posture of FileScanner::skipNotes().
     *
     * @var array<string,string>
     */
    private array $pluginSkips = [];

    /**
     * One skip-note per plugin that threw during any normalize() on this
     * instance: the run degraded (the plugin stays registered but every
     * traversal quarantines it from its throw point onward, per-call), and
     * the reason must stay named on the run's notes carrier instead of
     * surfacing as an exit-255 death.
     *
     * @return list<string>
     */
    public function pluginSkipNotes(): array
    {
        $notes = [];
        foreach ($this->pluginSkips as $fqcn => $reason) {
            $notes[] = sprintf(
                'normalization plugin %s skipped after throwing (run degraded): %s',
                $fqcn,
                $reason,
            );
        }
        return $notes;
    }

    public function normalize(Block $block): void
    {
        // engine-S25 (engine-028): the guard set of user-spelled variable
        // names used to cost its own full-tree NodeFinder pass over the
        // clone (collectUserVariableNames, gone). The copyNode walk that
        // BUILDS this clone already visits every node, so it fills the set
        // inline — normalize()'s preamble is one full-tree pass shorter.
        // The walk observes the AST as parsed; the pre-passes below run
        // AFTER collection. They only ever REMOVE subtrees, so on a
        // dbAware/trinity run the fused set can be a superset of the old
        // post-pre-pass one — a difference the set's only consumers
        // (getOrAssignVar's `__V\d+` seams) cannot observe unless a
        // dropped subtree spelled a variable literally `$__V<n>`, the
        // pathological case under disclosure in the step report.
        $userVarNames = [];
        $clone        = self::deepClone($block->ast, $userVarNames);

        // Pre-pass A — trinity-collapse (option 2).
        // Detects read → mutate → save and rewrites the three
        // statements as a single `__DB_UPSERT__("entity")` call. Runs
        // BEFORE DbOpCanonicalizer so it can pattern-match on the
        // original read/save call shapes; the synthetic upsert it
        // produces uses a `__DB_` prefix and is therefore preserved
        // by name canonicalisation.
        if ($this->trinityCollapse) {
            $registry = $this->dbOpRegistry ?? new DbOpRegistry();
            (new TrinityCollapser($registry))->apply($clone);
        }

        // Pre-pass B — rewrite recognised DB calls into canonical
        // `__DB_<OP>__(...)` synthetic FuncCall nodes BEFORE the
        // generic visitor runs so name canonicalisation sees the
        // synthetic op-name (which it preserves verbatim — the
        // `__DB_` prefix is treated as structural).
        if ($this->dbAware) {
            $dbCanon = new DbOpCanonicalizer($this->dbOpRegistry ?? new DbOpRegistry());
            $dbCanon->apply($clone);
        }

        $traverser = new NodeTraverser();
        $visitor   = new CanonicalizingVisitor(
            $this->mode,
            $this->plugins,
            $userVarNames,
        );
        $traverser->addVisitor($visitor);
        $stmts = $traverser->traverse([$clone]);
        // once-S69 (php-dup-finder-once-140): per-plugin containment
        // happened inside the visitor; remember WHICH plugins threw (first
        // reason each, memoised across this instance's calls) so the run
        // layer can surface them through the skip-notes seam. The skip set
        // deliberately does NOT carry into the next normalize() call: a
        // fresh traversal re-arms every plugin, which is what makes mint
        // (PreprocessWorker) and reload (BlockAstLoader) renormalise a
        // given AST identically — the quarantine is per-call, the note is
        // per-instance.
        foreach ($visitor->pluginSkips() as $fqcn => $reason) {
            $this->pluginSkips[$fqcn] ??= $reason;
        }
        $block->canonical = $stmts[0];

        // Low-memory mode: interning pass over the canonical AST. The
        // root is reassigned because a leaf-shaped root would intern to
        // an earlier pooled instance; composite roots (every extracted
        // block) come back identity-equal.
        if ($this->lowMemory && $this->nodePool !== null) {
            $block->canonical = $this->applyNodePool($block->canonical, $this->nodePool);
        }
    }

    /**
     * Deep-clone a PhpParser Node recursively without serialization overhead.
     *
     * PhpParser nodes are plain PHP objects with properties that may contain:
     * - Scalar values (string, int, float, bool)
     * - Arrays of child nodes
     * - Single child nodes
     * - null
     *
     * engine-S25 (engine-028): the walk already visits every node, so it can
     * optionally collect the guard set of user-spelled `Expr\Variable` names
     * into $userVarNames while copying (normalization's sentinel-aliasing
     * guard, engine-055 — see {@see CanonicalizingVisitor::getOrAssignVar()}
     * for the consumers). Collection records a name the moment the walk
     * reaches its Variable node, string names only; callers that do not need
     * the set omit the argument and pay nothing but one null check per node.
     * The visited slot set equals the old NodeFinder traversal because
     * getSubNodeNames' child set and the public-property copy set coincide
     * on parsed php-parser trees (pinned in NormalizerTest).
     *
     * @param array<string,true>|null $userVarNames by-reference out-param:
     *        names of every string-named Variable in the copied tree
     */
    public static function deepClone(Node $node, ?array &$userVarNames = null): Node
    {
        // engine-S15 (engine-017): copyNode() recurses per child slot and
        // every caller (normalize's :110 preamble, AntiUnifier, the apply
        // extractor, ShapeFingerprint, the census fold) used to be trusted
        // to feed bounded trees only. The entry now screens iteratively
        // against the one shared budget CacheBlob::MAX_DEPTH (via
        // CacheBlob::exceedsDepth); past it the documented failure is a
        // loud RuntimeException — never a C-stack crash, never a
        // silently aliased input masquerading as a clone.
        if (CacheBlob::exceedsDepth([$node])) {
            throw new \RuntimeException('Normalizer::deepClone() refuses nodes nesting deeper than CacheBlob::MAX_DEPTH (engine-017 depth pre-flight)');
        }
        return self::copyNode($node, $userVarNames);
    }

    /**
     * Walk a canonical AST bottom-up, intern each leaf via $pool, and
     * SPLICE the pooled instance into its parent's child slot so
     * structurally identical leaves across blocks genuinely share one
     * object — reducing RSS on large corpora (engine-008: the old pass
     * rebound only its local parameter, so nothing ever entered the
     * tree while the strongly-held first-seen store made the mode a
     * net memory regression).
     *
     * The walk iterates getSubNodeNames() — the public child-slot
     * contract of php-parser nodes — instead of a per-node reflection
     * walk (same finding: the reflection version allocated a
     * ReflectionClass per node, on exactly the corpora the mode
     * targets). Composite nodes pass through intern() unchanged, so
     * only leaf slots are rewritten; the walk returns the interned node
     * for the caller (or normalize()) to install.
     */
    private function applyNodePool(Node $node, CanonicalNodePool $pool): Node
    {
        foreach ($node->getSubNodeNames() as $name) {
            // isset() skips uninitialized typed slots and null children —
            // the same slots the old reflection walk skipped.
            if (!isset($node->$name)) {
                continue;
            }
            $value = $node->$name;
            if ($value instanceof Node) {
                $interned = $this->applyNodePool($value, $pool);
                if ($interned !== $value) {
                    $node->$name = $interned;
                }
            } elseif (is_array($value)) {
                foreach ($value as $k => $v) {
                    if ($v instanceof Node) {
                        $interned = $this->applyNodePool($v, $pool);
                        if ($interned !== $v) {
                            $node->$name[$k] = $interned;
                        }
                    }
                }
            }
        }

        return $pool->intern($node);
    }

    /**
     * Property names eligible for the recursive copy pass, per node
     * class. engine-030: the old walk built a fresh ReflectionClass and
     * enumerated getProperties() for EVERY node (~4.6 µs/node measured);
     * discovery now runs once per class and the hot loop is plain public
     * property access.
     *
     * @var array<class-string<Node>, list<string>>
     */
    private static array $copyableProperties = [];

    /**
     * Recursively copy a node and all its child nodes.
     *
     * The shallow `clone` already value-copies scalars and the whole
     * protected `attributes` array (arrays are copy-on-write by value in
     * PHP); the cached name list then drives the recursive pass over the
     * remaining public instance properties — exactly the property set the
     * old reflection walk copied (see {@see discoverCopyableProperties()}
     * for the static/protected delta, which is a self-assignment no-op
     * and the value-copied attributes array respectively).
     *
     * engine-S25: when $varNames is passed (non-null, pre-seeded by
     * deepClone's out-param), this same visit records the node's Variable
     * names — the fused replacement for the removed collectUserVariableNames
     * NodeFinder pass (engine-028). One `instanceof` plus `is_string` per
     * node, against a whole extra tree walk saved.
     *
     * @param array<string,true>|null $varNames by-reference guard-set sink
     *
     * @internal
     */
    private static function copyNode(Node $node, ?array &$varNames = null): Node
    {
        if ($varNames !== null && $node instanceof Node\Expr\Variable && is_string($node->name)) {
            $varNames[$node->name] = true;
        }

        $clone = clone $node;

        $names = self::$copyableProperties[$node::class]
            ??= self::discoverCopyableProperties($node::class);

        foreach ($names as $name) {
            // isset() reproduces the old walk's two skips: uninitialized
            // typed properties (isInitialized false) and null values.
            if (!isset($clone->$name)) {
                continue;
            }
            $value = $clone->$name;
            if (is_array($value)) {
                $clone->$name = self::copyArray($value, $varNames);
            } elseif ($value instanceof Node) {
                $clone->$name = self::copyNode($value, $varNames);
            }
        }

        return $clone;
    }

    /**
     * Public, non-static instance properties of a node class — the copy
     * set. Statics (String_::$replacements) were re-assigned to equal
     * copies by the old reflection walk; skipping them keeps that no-op
     * off the hot path. `attributes` is the only non-public instance
     * property any node class carries (NodeAbstract::$attributes, and it
     * is value-copied by the shallow clone), so skipping non-publics
     * loses nothing; the explicit name guard documents the dependency.
     *
     * @param class-string<Node> $class
     * @return list<string>
     */
    private static function discoverCopyableProperties(string $class): array
    {
        $names = [];
        foreach ((new \ReflectionClass($class))->getProperties() as $property) {
            if (
                $property->isStatic()
                || !$property->isPublic()
                || $property->getName() === 'attributes'
            ) {
                continue;
            }
            $names[] = $property->getName();
        }
        return $names;
    }

    /**
     * Deep-copy an array, cloning any Node instances encountered.
     *
     * @param array<mixed> $array
     * @param array<string,true>|null $varNames by-reference guard-set sink,
     *        threaded unchanged through the nested copy walk (engine-S25)
     * @return array<mixed>
     */
    private static function copyArray(array $array, ?array &$varNames = null): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            if ($value instanceof Node) {
                $result[$key] = self::copyNode($value, $varNames);
            } elseif (is_array($value)) {
                $result[$key] = self::copyArray($value, $varNames);
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }
}

/** @internal */
final class CanonicalizingVisitor extends NodeVisitorAbstract
{
    /** Shape of the generated variable-sentinel space (engine-055 guard). */
    private const GENERATED_VAR_SHAPE = '/^__V\d+$/';

    /** @var array<string,string> original user name → generated sentinel */
    private array $varRenames = [];
    private int $varCounter = 0;

    /** @var array<string,true> every user-spelled variable name of this block */
    private readonly array $userVarNames;

    /**
     * @var array<string,string> plugins quarantined THIS traversal —
     *        FQCN => one-line throw reason (once-S69, runPlugins).
     */
    private array $pluginSkips = [];

    /**
     * @param array<string,true> $userVarNames names collected during the
     *        deep-clone walk ({@see Normalizer::deepClone()}'s by-reference
     *        out-param, fused at engine-S25 from the engine-055
     *        collectUserVariableNames pass), so dealt sentinels can be
     *        steered clear of them.
     */
    public function __construct(
        private readonly string $mode,
        private readonly ?PluginRegistry $plugins = null,
        array $userVarNames = [],
    ) {
        $this->userVarNames = $userVarNames;
    }

    /**
     * Per-class memo maps for the two structural property probes the
     * hot visitor paths used to pay per node (engine-S25 / engine-028):
     * `property_exists($node, 'args')` on every enterNode in
     * default/aggressive, and `property_exists($node, 'attrGroups')`
     * on every enterNode in aggressive. Whether a node class declares
     * these slots is a class fact and the class set a parsed corpus
     * produces is fixed, so each distinct class is probed once and
     * every later node of it reads a bool from a static map. The
     * follow-up `is_array($node->…)` guards stay per-instance and
     * unchanged, so uninitialized typed slots and null values keep
     * bailing exactly as before.
     *
     * @var array<class-string<Node>, bool>
     */
    private static array $classCarriesArgs = [];

    /** @var array<class-string<Node>, bool> */
    private static array $classCarriesAttrGroups = [];

    /**
     * Return type intentionally bare (engine-039, the untyped
     * enterNode/leaveNode convention under the PHP 8.3 floor per
     * AGENTS.md): NodeVisitorAbstract::leaveNode declares
     * no native type and a null return is php-parser's "no replacement"
     * signal. The explicit @return names only the parts this visitor
     * actually returns, so the inherited `null|int|Node|Node[]` contract
     * union stops leaking into analysis.
     *
     * @return null|Node Replacement node, or null to leave it as-is
     */
    #[\Override]
    public function leaveNode(Node $node)
    {
        // engine-036(a): the Match_/Switch_ desugaring below is a
        // cross-parity fold — `match` (=== arms, no fall-through) and
        // `switch` (== arms, fall-through) genuinely differ, and
        // canonicalising both to one __MATCH__ sentinel made a
        // match-vs-switch pair report EXACT even under strict mode.
        // Strict keeps both shapes raw; the fold remains a
        // default/aggressive near-dup heuristic.
        if ($this->mode === 'strict') {
            return null;
        }
        // Transform Match_ and Switch_ into a shared __MATCH__ synthetic
        // FuncCall so they serialize to identical token streams and can
        // cluster together. Return the replacement node to the traverser.
        if ($node instanceof Node\Expr\Match_) {
            return $this->normalizeMatchAsSwitch($node);
        }
        if ($node instanceof Node\Stmt\Switch_) {
            // Switch_ is a Stmt but normalizeSwitchAsMatch returns an Expr.
            // Wrap it in Return so the traverser accepts the replacement AND
            // the result has the same structure (Return_(expr=FuncCall))
            // as the Match_ normalization which also produces Return_(FuncCall).
            return new Node\Stmt\Return_($this->normalizeSwitchAsMatch($node));
        }
        return null;
    }

    /**
     * once-029 (php-dup-finder-once-029): the user-plugin loop used to
     * sit below BOTH mode bail-outs, so a registered plugin only ever
     * saw nodes on the aggressive path — silently dead under
     * strict/default, contradicting the NormalizationPlugin contract.
     * The invocation now closes every mode branch: plugins run once
     * per node, after the built-in passes that particular mode
     * performs, and `visit()` receives the real mode name so a plugin
     * can self-gate. Aggressive ordering is unchanged (same position,
     * factored into runPlugins); strict/default are the newly-honest
     * legs. With no plugins registered the traversal is byte-identical
     * to before in all three modes.
     */
    #[\Override]
    public function enterNode(Node $node)
    {
        $this->canonicalizeVariables($node);
        if ($this->mode === 'strict') {
            $this->runPlugins($node);
            return null;
        }
        $this->canonicalizeLiterals($node);
        $this->canonicalizeNamedArgs($node);
        if ($this->mode !== 'aggressive') {
            $this->runPlugins($node);
            return null;
        }
        $this->canonicalizeNames($node);
        $this->canonicalizeAttributes($node);
        $this->runPlugins($node);
        return null;
    }

    /**
     * Hand the node to every registered plugin once this mode's
     * built-in passes have run over it — user-defined passes run last
     * within their mode so they see the canonical form the built-ins
     * produced (strict: identifier pass; default: + literals, named
     * args; aggressive: + name and attribute passes. The match/switch
     * fold replaces the node in leaveNode, after this visit).
     *
     * once-S69 (php-dup-finder-once-140): a user plugin that throws used
     * to detonate the whole run on every leg that renormalises outside
     * the worker's per-file catch — the BlockAstLoader.php:674 reload
     * leg called normalize() bare and died exit 255, and the once-S66
     * parent screen only proves CONSTRUCTION. The loop now contains each
     * visit() individually: the throwing plugin is quarantined for the
     * rest of THIS traversal (a plugin that threw once on this AST will
     * throw again on the next node and the reason must not flood), the
     * surviving plugins and the built-ins keep working, and the reason
     * rides up to {@see Normalizer::pluginSkipNotes()} for the skip-note
     * seam. The quarantine resets with every visitor, i.e. every
     * normalize() call re-arms the plugin from scratch — which is exactly
     * what keeps the worker's mint and the loader's reload hashing a
     * given AST identically: the containment is deterministic per call,
     * so fork zone and reload leg degrade the same node they died on
     * before.
     */
    private function runPlugins(Node $node): void
    {
        if ($this->plugins === null) {
            return;
        }
        foreach ($this->plugins->plugins() as $plugin) {
            $fqcn = $plugin::class;
            if (isset($this->pluginSkips[$fqcn])) {
                continue;
            }
            try {
                $plugin->visit($node, $this->mode);
            } catch (\Throwable $e) {
                // Flatten to one line: the note joins the plain-string
                // scan-notes carrier (report rows must stay single-line).
                $reason = trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '');
                $this->pluginSkips[$fqcn] = $reason !== '' ? $reason : $e::class;
            }
        }
    }

    /**
     * Plugins quarantined by throw during THIS traversal (FQCN => the
     * one-line reason captured at the first throw). Read back by
     * {@see Normalizer::normalize()} into its per-instance skip memo.
     *
     * @return array<string,string>
     */
    public function pluginSkips(): array
    {
        return $this->pluginSkips;
    }

    /**
     * Match_ and Switch_ surface canonicalisation.
     *
     * `match (x) { 1 => foo(), 2 => bar(), default => baz() }` and the
     * equivalent `switch (x) { case 1: foo(); break; case 2: bar(); break;
     * default: baz(); break; }` carry different node types but mean the
     * same thing. Both are rewritten to a synthetic `__MATCH__(subject,
     * cond1, body1, cond2, body2, ...)` FuncCall so they produce identical
     * serialized tokens and can cluster.
     *
     * engine-S07 (engine-008): the example above only folds if the switch's
     * surface noise is normalised first — a bare trailing `break;`/
     * `continue;` (the exclusive-case terminator; a top-level continue in a
     * switch targets the switch itself) is stripped from the case body, and
     * a lone-expression body (single `return <expr>;` or single expression
     * statement) is unwrapped to that expression, so `case 1: foo(); break;`
     * contributes the same bare `foo()` arg that `1 => foo()` already does.
     * Anything genuinely multi-statement keeps the Closure wrapper and stays
     * distinct from a single match arm.
     *
     * Known limitation, accepted under its mode gate (engine-036): a
     * fall-through switch case (`case 1: foo(); case 2: bar(); break;`)
     * folds as if its cases were exclusive arms, so the normalised form
     * does not model the shared execution. The heuristic trades that
     * fidelity for cross-parity grouping in default/aggressive; strict
     * never performs the fold at all, so the mis-fold cannot surface as
     * an EXACT verdict there.
     */
    private function normalizeMatchAsSwitch(Node\Expr\Match_ $node): Node\Expr\FuncCall
    {
        $args = [new Node\Arg($node->cond)]; // subject expression

        foreach ($node->arms as $arm) {
            if ($arm->conds === null) {
                // default arm — use 'default' string as sentinel key
                $args[] = new Node\Arg(new Node\Scalar\String_('default'));
            } else {
                // single or multi-cond arm — OR-chain multiple conditions
                $count = count($arm->conds);
                if ($count === 1) {
                    $args[] = new Node\Arg($arm->conds[0]);
                } else {
                    $condArg = $arm->conds[0];
                    for ($i = 1; $i < $count; $i++) {
                        $condArg = new Node\Expr\BinaryOp\BooleanOr($condArg, $arm->conds[$i]);
                    }
                    $args[] = new Node\Arg($condArg);
                }
            }

            $args[] = new Node\Arg($arm->body);
        }

        return new Node\Expr\FuncCall(
            new Node\Name('__MATCH__'),
            $args,
        );
    }

    /**
     * Canonicalise Switch_ into the same __MATCH__ synthetic FuncCall
     * shape that normalizeMatchAsSwitch produces for Match_.
     */
    private function normalizeSwitchAsMatch(Node\Stmt\Switch_ $node): Node\Expr\FuncCall
    {
        $args = [new Node\Arg($node->cond)]; // subject expression

        foreach ($node->cases as $case) {
            if ($case->cond === null) {
                // default case — use 'default' string as sentinel key
                $args[] = new Node\Arg(new Node\Scalar\String_('default'));
            } else {
                $args[] = new Node\Arg($case->cond);
            }

            // For case body: a trailing bare `break;`/`continue;` is the
            // exclusive-case terminator, not part of the arm's value, so it
            // is stripped first (engine-S07/engine-008); a level-carrying
            // `break 2;` escapes an OUTER structure and is kept. After the
            // strip, a lone `return <expr>;` or a lone expression statement
            // contributes its expression directly — the same bare Expr a
            // match arm passes through — so `case 1: foo(); break;` and
            // `1 => foo()` share tokens. A body of pure terminators is left
            // intact: `case 1: break;` has no match-side twin, and emptying
            // it would alias it with the bare fall-through marker `case 1:`.
            // The `->expr !== null` arm matters twice over: a bare `return;`
            // carries a null expr (which Arg::__construct rejects — the BUG-A
            // TypeError behind every worker-poison crash on switch-shaped
            // code), and letting it fall into the statement-list branch
            // encodes it EXPLICITLY as Closure{stmts:[Return_(null)]} instead
            // of silently aliasing it to the value-return form it never was.
            // The $stmts array here belongs to Normalizer::normalize()'s deep
            // clone, so stripping and wrapping never mutate the cached
            // original AST.
            $stmts = $case->stmts;
            while (
                count($stmts) > 1
                && self::isBareSwitchTerminator($stmts[count($stmts) - 1])
            ) {
                array_pop($stmts);
            }

            if (
                count($stmts) === 1
                && $stmts[0] instanceof Node\Stmt\Return_
                && $stmts[0]->expr !== null
            ) {
                $body = $stmts[0]->expr;
            } elseif (
                count($stmts) === 1
                && $stmts[0] instanceof Node\Stmt\Expression
            ) {
                $body = $stmts[0]->expr;
            } else {
                $body = new Node\Expr\Closure(['stmts' => $stmts]);
            }

            $args[] = new Node\Arg($body);
        }

        return new Node\Expr\FuncCall(
            new Node\Name('__MATCH__'),
            $args,
        );
    }

    /**
     * A bare `break;` / `continue;` sitting at the top level of a switch
     * case body terminates the switch itself (PHP counts the switch as the
     * first nesting level for both forms, and continue-targeting-switch is
     * the documented break-equivalent) — surface noise the match arm has no
     * twin of, so the fold strips it. `break 2;` / `continue 3;` carry a
     * level (non-null ->num) and escape an outer loop, so they are structural
     * and never stripped.
     */
    private static function isBareSwitchTerminator(Node $stmt): bool
    {
        return ($stmt instanceof Node\Stmt\Break_ || $stmt instanceof Node\Stmt\Continue_)
            && $stmt->num === null;
    }

    /**
     * Sort named arguments into a canonical (lexicographical) order.
     *
     * `foo(name: 1, age: 2)` and `foo(age: 2, name: 1)` are
     * semantically equivalent. The token serializer would treat them
     * as different. Reorder named args to a stable order so they
     * cluster.
     *
     * Positional args (no `name`) keep their original order — they're
     * order-significant.
     *
     * engine-007 (evaluation-order honesty): PHP 8 evaluates ALL
     * arguments in WRITTEN order, so both the named-bucket sort and the
     * positional-before-named re-merge are only sound while nothing in
     * the argument list observes them. Two flags disable the fold for
     * the whole node and leave written order untouched:
     *
     *   - any named arg value whose subtree contains a side-effecting
     *     node (calls, `new`, assignments, pre/post inc/dec, yield,
     *     include, throw-expr, … — the roster mirrors the private
     *     TrinityCollapser::EFFECTFUL_NODES list, see
     *     {@see self::ARG_EFFECTFUL_NODES}). `fmt(a: ++$i, b: ++$i)`
     *     and its swap return different values; they must stay
     *     DISTINCT canonical streams, not "EXACT modulo renaming".
     *   - any `spread` Arg (the `...$x` form — php-parser models it as
     *     `Arg::$unpack`), named or positional: a spread may legally
     *     trail named args (`foo(name: 1, ...$a)`), and the re-merge
     *     would move it ahead of their evaluation.
     *
     * One impure flag disables the sort for the whole call node.
     * Literal / variable / property-read buckets carry no flag, so the
     * common named-arg clone pairs keep folding exactly as before.
     */
    private function canonicalizeNamedArgs(Node $node): void
    {
        // engine-S25: the per-node property_exists probe is hoisted to a
        // per-class memo (engine-028); the is_array gate below keeps the
        // per-instance exactness the old combined guard had.
        $class = $node::class;
        if (!(self::$classCarriesArgs[$class] ??= property_exists($class, 'args'))) {
            return;
        }
        if (!is_array($node->args ?? null)) {
            return;
        }
        $positional = [];
        $named      = [];
        foreach ($node->args as $arg) {
            if ($arg instanceof Node\Arg && $arg->name instanceof Node\Identifier) {
                $named[] = $arg;
            } else {
                $positional[] = $arg;
            }
        }
        if (count($named) <= 1) {
            return;
        }
        foreach ($node->args as $arg) {
            if ($arg instanceof Node\Arg && $arg->unpack) {
                return; // engine-007: re-merge would reorder a trailing spread
            }
        }
        foreach ($named as $arg) {
            if (self::namedArgIsEffectful($arg)) {
                return; // engine-007: one impure flag disables the node's sort
            }
        }
        usort($named, static function (Node\Arg $a, Node\Arg $b): int {
            $an = $a->name instanceof Node\Identifier ? $a->name->name : '';
            $bn = $b->name instanceof Node\Identifier ? $b->name->name : '';
            return strcmp($an, $bn);
        });
        $node->args = array_merge($positional, $named);
    }

    /**
     * Node classes whose mere presence in a named-arg value subtree
     * makes argument order observable under PHP 8 written-order
     * evaluation ({@see self::canonicalizeNamedArgs()}). Deliberately
     * a private local copy of TrinityCollapser::EFFECTFUL_NODES: the
     * engine-007 note says a shared helper is welcome but neither
     * class may widen its public surface for the other, so both keep
     * the same roster behind their own private seam. Spread flags are
     * not expression nodes and are checked separately.
     */
    private const ARG_EFFECTFUL_NODES = [
        Node\Expr\FuncCall::class,
        Node\Expr\MethodCall::class,
        Node\Expr\NullsafeMethodCall::class,
        Node\Expr\StaticCall::class,
        Node\Expr\New_::class,
        Node\Expr\Clone_::class,
        Node\Expr\Assign::class,
        Node\Expr\AssignOp::class,
        Node\Expr\AssignRef::class,
        Node\Expr\PostInc::class,
        Node\Expr\PostDec::class,
        Node\Expr\PreInc::class,
        Node\Expr\PreDec::class,
        Node\Expr\Include_::class,
        Node\Expr\Eval_::class,
        Node\Expr\Exit_::class,
        Node\Expr\Throw_::class,
        Node\Expr\Yield_::class,
        Node\Expr\YieldFrom::class,
        Node\Expr\ShellExec::class,
        Node\Expr\Print_::class,
    ];

    /**
     * Iterative subtree probe over an Arg value for
     * {@see self::ARG_EFFECTFUL_NODES} — same stack discipline as
     * TrinityCollapser::rhsIsEffectful() (and the engine-017 depth
     * pre-flight on deepClone), so a deeply nested literal argument
     * cannot recurse the engine stack here either.
     */
    private static function namedArgIsEffectful(Node\Arg $arg): bool
    {
        /** @var list<Node> $stack */
        $stack = [$arg->value];
        while ($stack !== []) {
            /** @var Node $node */
            $node = array_pop($stack);
            foreach (self::ARG_EFFECTFUL_NODES as $class) {
                if ($node instanceof $class) {
                    return true;
                }
            }
            foreach ($node->getSubNodeNames() as $sub) {
                $value = $node->$sub;
                if ($value instanceof Node) {
                    $stack[] = $value;
                } elseif (is_array($value)) {
                    foreach ($value as $child) {
                        if ($child instanceof Node) {
                            $stack[] = $child;
                        }
                    }
                }
            }
        }
        return false;
    }

    /**
     * In `aggressive` mode, drop attribute decorations entirely so two
     * methods that differ only by `#[...]` annotations cluster
     * together. In `default` mode they remain on the canonical AST so
     * structurally identical methods with different attribute payloads
     * stay separate.
     */
    private function canonicalizeAttributes(Node $node): void
    {
        // engine-S25: same class-level memo as canonicalizeNamedArgs'
        // 'args' probe (engine-028); the is_array gate stays per-instance.
        $class = $node::class;
        if (!(self::$classCarriesAttrGroups[$class] ??= property_exists($class, 'attrGroups'))) {
            return;
        }
        if (is_array($node->attrGroups ?? null)) {
            /** @phpstan-ignore-next-line — every node carrying attrGroups accepts an array */
            $node->attrGroups = [];
        }
    }

    private function canonicalizeVariables(Node $node): void
    {
        // Declarations and uses share ONE handler (engine-055): the old
        // Param branch stamped a sentinel onto $node->var->name during
        // the Param visit, and the traverser then re-entered that very
        // child as a Variable whose (already-rewritten) name missed the
        // map — dealing a second slot, so the declaration canonicalised
        // to __V1 while the body read __V0 and the rename map soaked up
        // generated names as keys. A Param always carries a plain
        // Variable child, so the Variable branch below renames both
        // sites exactly once, in declaration order.
        if ($node instanceof Node\Expr\Variable && is_string($node->name)) {
            if ($node->name === 'this') {
                return; // keep $this — semantically distinct
            }
            $node->name = $this->getOrAssignVar($node->name);
            return;
        }
        // engine-036(b): the __FN wipe is a container-label collapse —
        // a default/aggressive convenience. It used to run ahead of the
        // strict bail-out in enterNode, so two same-shape differently-
        // named methods reported EXACT even under strict, erasing the
        // very identity strict exists to preserve. Strict now keeps
        // declaration names verbatim.
        if ($this->mode === 'strict') {
            return;
        }
        // Function and method declaration names are container labels, not
        // body content — collapse so two equally-shaped functions with
        // different names produce identical canonical hashes.
        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod) {
            $node->name = new Node\Identifier('__FN');
        }
    }

    /**
     * First-occurrence ordinal rename for local identifiers, guarded
     * against the two aliasing classes engine-055 names:
     *
     *  - A sentinel is never dealt to a name some user variable of this
     *    block literally carries, so `$__V0` cannot alias the generated
     *    space (the pathological spelling intentionally stops clumping
     *    with ordinary variables — the trade that buys collision safety).
     *  - A generated-shaped name that is NOT a user variable of the
     *    block is a rename artifact (a pass re-entering an already
     *    renamed node); renaming it again would mint a phantom slot and
     *    pollute the map with generated keys, so it passes through.
     */
    private function getOrAssignVar(string $original): string
    {
        if (isset($this->varRenames[$original])) {
            return $this->varRenames[$original];
        }
        if (preg_match(self::GENERATED_VAR_SHAPE, $original) === 1
            && !isset($this->userVarNames[$original])
        ) {
            return $original;
        }
        do {
            $token = '__V' . $this->varCounter++;
        } while (isset($this->userVarNames[$token]));
        $this->varRenames[$original] = $token;
        return $token;
    }

    private function canonicalizeLiterals(Node $node): void
    {
        if ($node instanceof Node\Scalar\String_) {
            $node->value = '__STR';
            return;
        }
        if ($node instanceof Node\Scalar\Int_) {
            $node->value = 0;
            return;
        }
        if ($node instanceof Node\Scalar\Float_) {
            $node->value = 0.0;
            return;
        }
        if ($node instanceof Node\Scalar\InterpolatedString) {
            foreach ($node->parts as $p) {
                if ($p instanceof Node\InterpolatedStringPart) {
                    $p->value = '__STR';
                }
            }
        }
    }

    /**
     * Aggressive-mode name pass: every recognised call/property/class
     * identifier is replaced by its name-stamped sentinel (`__CALL_send`,
     * `__PROP_total`, `__CLASS_Repo`).
     *
     * engine-002: the old scheme numbered these maps by first occurrence
     * within the block. A branch-role-swapped pair (`if($f){$o->send($m)}
     * else{$o->log($e)}` vs the arms exchanged) re-deals the ordinal
     * maps isomorphically — both sides canonicalise to byte-identical
     * streams and the detector stamps the pair EXACT similarity 1.00,
     * which is a behavior inversion, not a type-1 clone. A stamp that
     * embeds the name is injective on the identifier space: the same
     * name is the same token at every position (shared framework
     * vocabularies — the two SQL-builders of the mode's stated purpose
     * — still merge byte-identically), while any permutation of names
     * across arms changes at least one token and can no longer hide
     * behind slot order. Cross-vocabulary shape twins fall out of the
     * exact tier into the Jaccard/TED tiers, where Util\IdentifierIds
     * folds the stamps symmetrically.
     *
     * Variables keep first-occurrence ordinals on purpose: local-name
     * agnosticism is the mode's pass-#1 contract and variable slots
     * carry no cross-block identity claim.
     */
    private function canonicalizeNames(Node $node): void
    {
        // method/function call names
        if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier) {
            $node->name = new Node\Identifier('__CALL_' . $node->name->name);
            return;
        }
        if ($node instanceof Node\Expr\NullsafeMethodCall && $node->name instanceof Node\Identifier) {
            $node->name = new Node\Identifier('__CALL_' . $node->name->name);
            return;
        }
        if ($node instanceof Node\Expr\StaticCall && $node->name instanceof Node\Identifier) {
            $node->name = new Node\Identifier('__CALL_' . $node->name->name);
            // also fold the class name
            if ($node->class instanceof Node\Name) {
                $node->class = new Node\Name('__CLASS_' . $node->class->toString());
            }
            return;
        }
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = $node->name->toString();
            // keep core functions that change structural meaning of clone
            if (!self::isStructuralFunction($name)) {
                $node->name = new Node\Name('__CALL_' . $name);
            }
            return;
        }
        // property access
        if ($node instanceof Node\Expr\PropertyFetch && $node->name instanceof Node\Identifier) {
            $node->name = new Node\Identifier('__PROP_' . $node->name->name);
            return;
        }
        if ($node instanceof Node\Expr\NullsafePropertyFetch && $node->name instanceof Node\Identifier) {
            $node->name = new Node\Identifier('__PROP_' . $node->name->name);
            return;
        }
        if ($node instanceof Node\Expr\StaticPropertyFetch && $node->name instanceof Node\VarLikeIdentifier) {
            $node->name = new Node\VarLikeIdentifier('__PROP_' . $node->name->name);
            return;
        }
        // class constant fetch and `new X`
        if ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name) {
            $node->class = new Node\Name('__CLASS_' . $node->class->toString());
            return;
        }
        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
            $node->class = new Node\Name('__CLASS_' . $node->class->toString());
            return;
        }
        if ($node instanceof Node\Expr\Instanceof_ && $node->class instanceof Node\Name) {
            $node->class = new Node\Name('__CLASS_' . $node->class->toString());
            return;
        }
    }

    /**
     * Functions whose semantics change clustering — keep their names.
     *
     * Synthetic `__DB_<OP>__` calls produced by
     * {@see DbOpCanonicalizer} are treated structurally so the op
     * name survives the aggressive name pass; without this, two
     * canonicalised DB ops would collapse to `__CALL___DB_READ__` and
     * the pass would stamp over the very signal we just synthesised.
     */
    private static function isStructuralFunction(string $name): bool
    {
        static $keep = [
            'isset' => true, 'empty' => true, 'unset' => true,
            'count' => true, 'is_array' => true, 'is_null' => true,
            'is_string' => true, 'is_int' => true, 'is_numeric' => true,
            'array_map' => true, 'array_filter' => true, 'array_reduce' => true,
        ];
        if (isset($keep[strtolower($name)])) {
            return true;
        }
        // Synthetic DB-op tokens (see DbOpCanonicalizer).
        return str_starts_with($name, '__DB_');
    }
}
