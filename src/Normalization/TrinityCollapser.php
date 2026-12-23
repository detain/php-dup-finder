<?php
declare(strict_types=1);

namespace Phpdup\Normalization;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Collapses the canonical CRUD trinity — *read → mutate → save* —
 * into a single synthetic `__DB_UPSERT__(__DB_T_entity)` token so
 * differently-spelled ORM trinities for the same entity (Active
 * Record `save()`, Doctrine `persist()`+`flush()`, builder chains)
 * reduce to one canonical shape.
 *
 * **The pattern**
 *
 * ```php
 * $user = User::find($id);          // read     (DbOpRegistry::OP_READ, generic tier gated — engine-005)
 * $user->name = 'Bob';              // mutate   (property or setter, 1+ times)
 * $user->save();                    // save     (DbOpRegistry::OP_WRITE)
 * ```
 *
 * …rewrites to a single statement:
 *
 * ```php
 * __DB_UPSERT__(__DB_T_user);
 * ```
 *
 * The fold does NOT bridge to the raw-SQL side. A raw
 * `UPDATE users ...` promoted by {@see DbOpCanonicalizer} becomes
 * `__DB_WRITE__(__DB_T_users, __DB_V_UPDATE, __DB_COLS_*())` — a
 * different callee token (`__DB_WRITE__`, not `__DB_UPSERT__`; the
 * `__DB_QUERY__` callee mints only for verbs its `verbToOp()` fails
 * to recognise) and a different argument shape (verb and column-set
 * payload tokens beside the table, not the entity name alone). Both
 * callee and payload names ride the aggressive pass verbatim — the
 * structural-function keep plus the deliberate no-op roster in
 * {@see \Phpdup\Util\IdentifierIds} (engine-002) — so the two token
 * streams never reduce to the same shape: a trinity fold clusters
 * with trinity folds of the same entity, a raw UPDATE with raw
 * folds of the same table/verb/column signature, never across the
 * divide. The bridge that WOULD merge them — canonicalizing
 * `__DB_UPSERT__` into the SQL-write fold — is a detection-semantics
 * change, deliberately left unimplemented.
 *
 * **Recognised read variants**
 *
 *   - Static call: `Model::find($id)`, `Model::findOrFail($id)`,
 *     `Model::firstWhere(...)`.
 *   - Instance call: `$em->find(User::class, $id)`,
 *     `$repo->findOneBy([...])`, `$db->table('users')->find($id)`.
 *
 * Reads whose method name sits in the registry's generic name tier
 * (`get` / `all`) additionally require DB receiver evidence through
 * the shared {@see DbOpRegistry::hasReceiverEvidence()} oracle —
 * `$container->get('mailer')` is DI wiring, not a DB read
 * (engine-005; mirrors the {@see DbOpCanonicalizer} gate).
 *
 * **Recognised mutate variants**
 *
 *   - Property assignment: `$x->name = 'Bob'`, `$x->name .= 'X'`.
 *   - Setter method whose name carries a camel/underscore boundary
 *     after a mutator family verb: `$x->setName('Bob')`,
 *     `$x->forceFill([...])` (engine-002: the old raw-prefix loop
 *     erased `withdraw()` under `with` and `setup()` under `set`;
 *     the `with` family is dropped entirely — PSR-7/Doctrine
 *     `with*()` returns a clone and Laravel `with*()` is eager-load
 *     query building, so neither mutates the receiver at all). A
 *     verb the registry classifies as OP_WRITE (`$x->update([...])`)
 *     is this trinity's save terminator, never a mutate.
 *
 * **Recognised save variants**
 *
 *   - Active Record style: `$x->save()`, `$x->update([...])`.
 *   - Doctrine style:      `$em->flush()` (DB-bound receiver —
 *     engine-001), `$em->persist($x)`.
 *
 * **Conservative dataflow**
 *
 * The collapser tracks the *bound variable* of the read and only
 * absorbs mutate/save statements that target the same variable. A
 * stray non-mutate statement breaks the chain — the collapser then
 * abandons that read and resumes scanning. Doctrine's `flush()` counts
 * as a save terminator only when its receiver is DB-bound (engine-001:
 * the old receiver-blind fold turned `$stream->flush()` into a bogus
 * save, making a lost update an EXACT clone of the real trinity). See
 * {@see self::isSaveOf()} for the accepted arms.
 *
 * Two further gates keep the synthetic write honest:
 *
 *   - **A save terminator is mandatory.** A read followed by mutates
 *     that runs to the end of the statement list *without* a save is a
 *     lost update, not an upsert — collapsing it would fabricate a
 *     write the code never performs and report the buggy function as a
 *     1.00 clone of the correct one.
 *   - **No absorbed position may drop a side effect.** The absorb
 *     deletes the whole mutate statement, so every deleted position
 *     is probed (engine-006): the assignment RHS (`$x->prop = <RHS>`
 *     must be a plain value), the absorbed left-hand offsets (a
 *     dynamic property name `$x->{<expr>}` or array dim `$x[<expr>]`),
 *     and the setter call's arguments (`$x->setTotal(<expr>)`). The
 *     setter *call itself* is exempt — it is the mutation the token
 *     stands for — but an effectful argument
 *     (`$x->withTotal($this->persistAndCompute())`-shaped work in an
 *     `Arg->value`) would vanish with it, so the trinity is abandoned
 *     instead. Non-`Arg` placeholders (first-class-callable holes)
 *     fail closed the same way.
 *
 * **Risk profile**
 *
 * Slightly higher than option 1 (DbOpCanonicalizer alone): false
 * matches happen when an unrelated statement is misclassified as a
 * mutate. The walker is intentionally short-circuited to keep
 * pattern coverage narrow — false misses (a real trinity not
 * collapsed) are preferable to false matches. Off by default; gated
 * behind `--trinity-collapse` (CLI) / `trinity_collapse: true`
 * (JSON).
 */
final class TrinityCollapser extends NodeVisitorAbstract
{
    /**
     * Expression nodes that do observable work beyond computing a
     * value — anything that can persist, mutate state elsewhere, or
     * transfer control. An assignment right-hand side containing one
     * of these cannot be folded into the synthetic upsert without
     * silently discarding the effect.
     *
     * @var list<class-string<Node\Expr>>
     */
    private const EFFECTFUL_NODES = [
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
     * Camel-boundary mutator verb vocabulary (engine-002). The old
     * `str_starts_with` loop over a raw verb list classified
     * `withdraw()` under `with`, `setup()` under `set`, `address()`
     * under `add` — and a classified mutate is REMOVED from the
     * canonical stream, erasing real business logic from the side
     * that sees only the fold. A setter verb now absorbs only when it
     * begins with a mutator family and the next character is a word
     * boundary (upper-camel or `_`); `with` is dropped from the
     * families altogether (PSR-7/Doctrine withers clone, Laravel
     * `with*()` eager-loads — neither writes the receiver). Registry
     * OP_WRITE verbs are separately refused as mutators in
     * {@see self::isMutateOf()} so they stay save terminators.
     */
    private const MUTATOR_VERB_PATTERN =
        '/^(?:set|add|remove|append|replace|force|update|change|modify)[A-Z_]/';

    /**
     * Receiver-evidence set consulted through the lifted registry
     * oracle ({@see DbOpRegistry::hasReceiverEvidence()}) for generic
     * tier read names — engine-005. The default vocabulary; the
     * constructor seam that extends it lives on {@see DbOpCanonicalizer}
     * (config wiring is a booked follow-up), so the collapser consumes
     * the shared default map.
     *
     * @var array<string,true>
     */
    private readonly array $receiverEvidenceNames;

    public function __construct(
        private readonly DbOpRegistry $registry = new DbOpRegistry(),
    ) {
        $this->receiverEvidenceNames = DbOpRegistry::defaultReceiverEvidenceNames();
    }

    /**
     * Apply trinity collapse to a single AST root.
     *
     * Mutates $root in-place. Idempotent: running twice produces the
     * same shape because synthetic `__DB_UPSERT__` calls aren't reads.
     */
    public function apply(Node $root): void
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor($this);
        $traverser->traverse([$root]);
    }

    /**
     * Walk every node that carries a `stmts` statement-array and
     * collapse trinities inside it. Functions, methods, closures,
     * if/else branches, loop bodies, try/catch — anything with a
     * stmt list — gets the same scan.
     *
     * Return type intentionally bare (engine-039, the untyped
     * enterNode/leaveNode convention under the PHP 8.3 floor per
     * AGENTS.md): NodeVisitorAbstract::leaveNode declares
     * none, and php-parser reads a null return as "no replacement" —
     * this visitor mutates $node in place and never replaces it.
     *
     * @return null Always — in-place mutation only, no replacement
     */
    #[\Override]
    public function leaveNode(Node $node)
    {
        if (property_exists($node, 'stmts') && is_array($node->stmts ?? null)) {
            /** @var list<Node\Stmt> $stmts */
            $stmts = $node->stmts;
            $collapsed = $this->collapse($stmts);
            if ($collapsed !== $stmts) {
                $node->stmts = $collapsed;
            }
        }
        // If_ also has elseifs and an else with their own stmts,
        // already covered by leaveNode visiting them recursively.
        return null;
    }

    /**
     * Scan a flat stmt array for read-mutate-save trinities. Returns
     * the original array unchanged when no trinity is found.
     *
     * @param list<Node\Stmt> $stmts
     * @return list<Node\Stmt>
     */
    public function collapse(array $stmts): array
    {
        $out = [];
        $i = 0;
        $n = count($stmts);
        while ($i < $n) {
            $found = $this->matchTrinity($stmts, $i);
            if ($found === null) {
                $out[] = $stmts[$i];
                $i++;
                continue;
            }
            [$consumed, $entity] = $found;
            $out[] = $this->buildUpsert($entity, $stmts[$i]->getAttributes());
            $i += $consumed;
        }
        return $out;
    }

    /**
     * If `$stmts[$start]` opens a trinity, return
     * `[stmtsConsumed, entity]`. Otherwise return null.
     *
     * @param list<Node\Stmt> $stmts
     * @return array{0:int,1:?string}|null
     */
    private function matchTrinity(array $stmts, int $start): ?array
    {
        $first = $stmts[$start] ?? null;
        if (!$first instanceof Node\Stmt\Expression
            || !$first->expr instanceof Node\Expr\Assign
        ) {
            return null;
        }

        // Read-target variable must be a plain variable.
        if (!$first->expr->var instanceof Node\Expr\Variable
            || !is_string($first->expr->var->name)
        ) {
            return null;
        }
        $varName = $first->expr->var->name;

        // RHS must be a recognised read.
        $entity = $this->classifyRead($first->expr->expr);
        if ($entity === null) {
            return null;
        }

        $mutateCount = 0;
        $sawSave = false;
        $j = $start + 1;
        $n = count($stmts);

        // Variables the trinity itself touches — seeded from the read
        // statement, extended by every absorbed mutate. The flush()
        // save arm consults this set plus the lifted evidence oracle
        // (engine-001); it never grows from a save candidate itself.
        /** @var array<string,true> $trinityVars */
        $trinityVars = [];
        self::collectVariableNames($first, $trinityVars);

        while ($j < $n) {
            $next = $stmts[$j];
            if ($this->isMutateOf($next, $varName)) {
                if (self::mutateDropsSideEffects($next)) {
                    // Absorbing it would erase a side-effecting
                    // computation from the canonical stream.
                    return null;
                }
                $mutateCount++;
                self::collectVariableNames($next, $trinityVars);
                $j++;
                continue;
            }
            if ($this->isSaveOf($next, $varName, $trinityVars)) {
                $sawSave = true;
                $j++;
                break;
            }
            // Unrelated statement — abandon trinity.
            return null;
        }

        // A trinity is read + 1+ mutates + an explicit save terminator:
        // only the isSaveOf branch sets $sawSave, and on that path $j
        // ends one past the consumed save. Falling out of the loop with
        // $j >= $n means the mutate run reached end-of-body — nothing
        // was ever persisted, so a collapse would invent a write.
        if (!$sawSave || $mutateCount === 0) {
            return null;
        }
        return [$j - $start, $entity[1]];
    }

    /**
     * If $expr is a recognised DB read call, return
     * `[op, entity]`; otherwise null.
     *
     * Generic name-tier reads (`get`/`all`, engine-005): a tier name
     * classifies as a read only when the call carries DB receiver
     * evidence — the same oracle {@see DbOpCanonicalizer} consults
     * before folding a `__DB_READ__` token. Without it,
     * `$container->get('mailer')` (DI wiring, `Config::get()` facades)
     * was read arm #1 of a fabricated `__DB_UPSERT__` trinity.
     *
     * @return array{0:string,1:?string}|null
     */
    private function classifyRead(Node\Expr $expr): ?array
    {
        if ($expr instanceof Node\Expr\StaticCall && $expr->name instanceof Node\Identifier) {
            $op = $this->registry->lookupMethod($expr->name->name);
            if ($op !== DbOpRegistry::OP_READ) {
                return null;
            }
            // Tier verb on a static: the class' last segment is the
            // evidence candidate (`Model::all()` folds,
            // `Config::get()` does not) — mirroring the canonicalizer's
            // static gate.
            if (
                $this->registry->requiresReceiverEvidence($expr->name->name)
                && !DbOpRegistry::classSegmentIsEvidence($expr->class, $this->receiverEvidenceNames)
            ) {
                return null;
            }
            $entity = $expr->class instanceof Node\Name
                ? $this->lastSegment($expr->class->toString())
                : null;
            return [$op, $entity];
        }
        if (($expr instanceof Node\Expr\MethodCall
            || $expr instanceof Node\Expr\NullsafeMethodCall)
            && $expr->name instanceof Node\Identifier
        ) {
            $op = $this->registry->lookupMethod($expr->name->name);
            if ($op !== DbOpRegistry::OP_READ) {
                return null;
            }
            // Tier verb on an instance chain: receiver walk for seed
            // literal / evidence name / evidence class seed — the
            // lifted shared oracle (engine-005).
            if (
                $this->registry->requiresReceiverEvidence($expr->name->name)
                && !DbOpRegistry::hasReceiverEvidence($expr, $this->receiverEvidenceNames)
            ) {
                return null;
            }
            // Doctrine: $em->find(User::class, $id) — first arg may be a class const.
            $entity = $this->extractEntityFromFirstArg($expr->args)
                ?? $this->extractTableFromBuilderChain($expr);
            return [$op, $entity];
        }
        return null;
    }

    /**
     * Whether $stmt is a mutation of $varName — either property
     * assignment (`$x->p = ...`, `$x->p .= ...`), ArrayAccess
     * (`$x['key'] = ...`, `$x[] = ...`), or a setter call
     * (`$x->setP(...)`, `$x->forceFill(...)`).
     *
     * @return bool
     */
    private function isMutateOf(Node\Stmt $stmt, string $varName): bool
    {
        if (!$stmt instanceof Node\Stmt\Expression) {
            return false;
        }
        $expr = $stmt->expr;

        // $x->prop = … (or any AssignOp variant — .= |= += etc.)
        if ($expr instanceof Node\Expr\Assign
            || $expr instanceof Node\Expr\AssignOp
        ) {
            $target = $expr->var;
            // Property assignment: $x->prop = …
            if ($target instanceof Node\Expr\PropertyFetch
                && $target->var instanceof Node\Expr\Variable
                && $target->var->name === $varName
            ) {
                return true;
            }
            // ArrayDimFetch assignment: $x['key'] = … or $x[] = …
            if ($target instanceof Node\Expr\ArrayDimFetch
                && $target->var instanceof Node\Expr\Variable
                && $target->var->name === $varName
            ) {
                return true;
            }
        }

        // $x->setName(…), $x->forceFill(…), $x->updateQuietly(…) —
        // accept a method call on $x whose verb matches the boundary
        // vocabulary (engine-002: whole-word families, no raw prefix
        // hits; a registry WRITE verb is this trinity's save
        // terminator — isSaveOf() below — not a property mutate).
        if ($expr instanceof Node\Expr\MethodCall
            && $expr->var instanceof Node\Expr\Variable
            && $expr->var->name === $varName
            && $expr->name instanceof Node\Identifier
        ) {
            if (preg_match(self::MUTATOR_VERB_PATTERN, $expr->name->name) !== 1) {
                return false;
            }
            return $this->registry->lookupMethod($expr->name->name) !== DbOpRegistry::OP_WRITE;
        }
        return false;
    }

    /**
     * Whether absorbing a mutate statement into the synthetic upsert
     * would silently drop a side effect. The absorb deletes the whole
     * statement, so every position the deletion reaches is probed
     * against {@see self::EFFECTFUL_NODES} (engine-006):
     *
     *   - assignment RHS: `$x->prop = <RHS>` / `$x['k'] = <RHS>` and
     *     their compound variants;
     *   - absorbed left-hand offsets: a dynamic property name
     *     `$x->{<expr>}` or an array-dim expression `$x[<expr>] = …`
     *     vanishes with the statement;
     *   - setter arguments: the call itself is the mutation the token
     *     represents, but its arguments are deleted too, so
     *     `$x->setTotal($this->persistAndCompute())` abandons the
     *     fold; a non-`Arg` placeholder (first-class-callable hole
     *     `$x->setTotal(...)`) fails closed.
     *
     * Boundary: magic `__get`/`__call` receivers are invisible to the
     * AST, so a plain property fetch counts as pure; callee signatures
     * that take a parameter by reference are equally invisible, so a
     * variable-named argument is treated as pure (same disclosure the
     * class always made about effects the AST cannot see).
     */
    private static function mutateDropsSideEffects(Node\Stmt $stmt): bool
    {
        if (!$stmt instanceof Node\Stmt\Expression) {
            return false;
        }
        $expr = $stmt->expr;
        if ($expr instanceof Node\Expr\Assign || $expr instanceof Node\Expr\AssignOp) {
            return self::rhsIsEffectful($expr->expr)
                || self::assignOffsetIsEffectful($expr->var);
        }
        if ($expr instanceof Node\Expr\MethodCall) {
            return self::callArgsAreEffectful($expr->args);
        }
        return false;
    }

    /**
     * Whether the deleted left-hand offset of an absorbed assignment
     * computes anything observable: `$a->{<expr>} = …` (non-Identifier
     * property name) or `$a[<expr>] = …` (ArrayDimFetch dim). Plain
     * reads (`$a->{$key}`, `$a[$i]`) carry no effect and stay foldable.
     */
    private static function assignOffsetIsEffectful(Node\Expr $target): bool
    {
        if ($target instanceof Node\Expr\PropertyFetch && !$target->name instanceof Node\Identifier) {
            return self::rhsIsEffectful($target->name);
        }
        if ($target instanceof Node\Expr\ArrayDimFetch && $target->dim !== null) {
            return self::rhsIsEffectful($target->dim);
        }
        return false;
    }

    /**
     * Whether any deleted argument position of an absorbed setter call
     * computes anything observable. `Arg->value` runs through the same
     * {@see self::rhsIsEffectful()} probe as an assignment RHS; spread
     * `…$plain` is judged on its value (reading a variable is pure);
     * anything that is not an `Arg` at all (VariadicPlaceholder and
     * friends) cannot be certified and refuses the fold.
     *
     * @param array<array-key,Node\Arg|Node\VariadicPlaceholder|Node\ArgPlaceholder> $args
     */
    private static function callArgsAreEffectful(array $args): bool
    {
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg) {
                return true;
            }
            if (self::rhsIsEffectful($arg->value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Iterative subtree probe for {@see self::EFFECTFUL_NODES} — the
     * stack discipline mirrors {@see \Phpdup\Util\AstSerializer::nodeCount()}
     * so a deeply nested literal cannot recurse the engine stack.
     */
    private static function rhsIsEffectful(Node\Expr $rhs): bool
    {
        /** @var list<Node> $stack */
        $stack = [$rhs];
        while ($stack !== []) {
            /** @var Node $node */
            $node = array_pop($stack);
            foreach (self::EFFECTFUL_NODES as $class) {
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
     * Names of every plain `Variable` node under $stmt, merged into
     * $into. Dynamic-variable names (`$$x`) are non-string and skipped.
     * The iterative stack discipline mirrors {@see self::rhsIsEffectful()}
     * so a wide statement cannot recurse the engine stack.
     *
     * @param array<string,true> $into
     */
    private static function collectVariableNames(Node\Stmt $stmt, array &$into): void
    {
        /** @var list<Node> $stack */
        $stack = [$stmt];
        while ($stack !== []) {
            /** @var Node $node */
            $node = array_pop($stack);
            if ($node instanceof Node\Expr\Variable && is_string($node->name)) {
                $into[$node->name] = true;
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
    }

    /**
     * Whether $stmt is a save terminator: `$x->save()`,
     * `$x->update()`, a DB-bound `$em->flush()`, or `$em->persist($x)`.
     *
     * The flush() arm is receiver-gated (engine-001). It folds only
     * when the receiver is bound to database work: either a plain
     * variable the trinity itself touches through its read/mutate
     * statements ($trinityVars — covers the entity itself and the
     * manager the read was issued on), or a receiver chain the lifted
     * {@see DbOpRegistry::hasReceiverEvidence()} oracle reads as
     * DB-evidenced (`$db->flush()`, `$this->em->flush()`, a
     * table-seeded builder chain). A foreign `$stream->flush()` is
     * somebody else's unit of work — accepting it blindly fabricated
     * a write for a lost update, the PDDETECT `t1` EXACT pair.
     *
     * @param array<string,true> $trinityVars Variables touched by the
     *                                        read and absorbed mutates.
     */
    private function isSaveOf(Node\Stmt $stmt, string $varName, array $trinityVars): bool
    {
        if (!$stmt instanceof Node\Stmt\Expression) {
            return false;
        }
        $expr = $stmt->expr;
        if (!$expr instanceof Node\Expr\MethodCall
            || !$expr->name instanceof Node\Identifier
        ) {
            return false;
        }
        $methodName = strtolower($expr->name->name);

        // $x->save() / $x->update(...) — receiver-bound write.
        if ($expr->var instanceof Node\Expr\Variable
            && $expr->var->name === $varName
        ) {
            $op = $this->registry->lookupMethod($expr->name->name);
            return $op === DbOpRegistry::OP_WRITE;
        }

        // $em->flush() — DB-bound receiver only (engine-001): trinity-
        // touched variable, else the lifted receiver-evidence oracle.
        if ($methodName === 'flush') {
            if (
                $expr->var instanceof Node\Expr\Variable
                && is_string($expr->var->name)
                && isset($trinityVars[$expr->var->name])
            ) {
                return true;
            }
            return DbOpRegistry::hasReceiverEvidence($expr, $this->receiverEvidenceNames);
        }

        // $em->persist($x) — first arg is the variable.
        if ($methodName === 'persist') {
            $arg0 = $expr->args[0] ?? null;
            return $arg0 instanceof Node\Arg
                && $arg0->value instanceof Node\Expr\Variable
                && $arg0->value->name === $varName;
        }

        return false;
    }

    /**
     * Build a `__DB_UPSERT__(__DB_T_entity)` synthetic statement.
     *
     * @param array<string,mixed> $attrs Source-position attributes from the
     *                                   trinity's first statement.
     */
    private function buildUpsert(?string $entity, array $attrs): Node\Stmt\Expression
    {
        // engine-002 (eng-02): the entity rides a NAME token, never a
        // string literal — aggressive mode erases literals to `__STR`,
        // which folded `User::find→save` trinitys and `Order::find→
        // save` trinitys into one fabricated EXACT. The nested
        // `__DB_T_<entity>` zero-arg call (the COLS mint venue — bare
        // Node\Name is not a Node\Expr) keeps the pair name-honest in
        // ALL modes (IdentifierIds deliberately leaves the shape
        // unfolded).
        $call = new Node\Expr\FuncCall(
            new Node\Name('__DB_UPSERT__'),
            [new Node\Arg(new Node\Expr\FuncCall(new Node\Name(
                '__DB_T_' . ($entity !== null && $entity !== '' ? strtolower($entity) : '?'),
            )))],
        );
        $call->setAttribute(DbOpCanonicalizer::ATTR_OP, 'db.upsert');
        return new Node\Stmt\Expression($call, $attrs);
    }

    /**
     * The entity is present only when the first arg is a real Arg; any
     * placeholder (VariadicPlaceholder / php-parser 5.9 ArgPlaceholder)
     * or a key-unspecified list with no 0 entry yields null — matching
     * php-parser's actual `CallLike::args` shape.
     *
     * @param array<array-key,Node\Arg|Node\VariadicPlaceholder|Node\ArgPlaceholder> $args
     */
    private function extractEntityFromFirstArg(array $args): ?string
    {
        $first = $args[0] ?? null;
        if (!$first instanceof Node\Arg) {
            return null;
        }
        if ($first->value instanceof Node\Expr\ClassConstFetch
            && $first->value->class instanceof Node\Name
            && $first->value->name instanceof Node\Identifier
            && strtolower($first->value->name->name) === 'class'
        ) {
            return $this->lastSegment($first->value->class->toString());
        }
        if ($first->value instanceof Node\Scalar\String_) {
            return $first->value->value;
        }
        return null;
    }

    /**
     * Walk the receiver chain of a method-call read to find a
     * `table('users')` / `from('users')` seed call, mirroring the
     * walker in {@see DbOpCanonicalizer}.
     */
    private function extractTableFromBuilderChain(Node\Expr $node): ?string
    {
        $cursor = $node;
        for ($i = 0; $i < 10; $i++) {
            $var = $cursor->var ?? null;
            if ($var === null) {
                return null;
            }
            if ($var instanceof Node\Expr\StaticCall) {
                $methodName = $var->name instanceof Node\Identifier ? strtolower($var->name->name) : '';
                if (in_array($methodName, ['table', 'from', 'into'], true)) {
                    $arg0 = $var->args[0] ?? null;
                    if ($arg0 instanceof Node\Arg && $arg0->value instanceof Node\Scalar\String_) {
                        return $arg0->value->value;
                    }
                }
                if ($var->class instanceof Node\Name) {
                    return $this->lastSegment($var->class->toString());
                }
                return null;
            }
            if ($var instanceof Node\Expr\MethodCall || $var instanceof Node\Expr\NullsafeMethodCall) {
                $methodName = $var->name instanceof Node\Identifier ? strtolower($var->name->name) : '';
                if (in_array($methodName, ['table', 'from', 'into'], true)) {
                    $arg0 = $var->args[0] ?? null;
                    if ($arg0 instanceof Node\Arg && $arg0->value instanceof Node\Scalar\String_) {
                        return $arg0->value->value;
                    }
                }
                $cursor = $var;
                continue;
            }
            return null;
        }
        return null;
    }

    /** `App\Models\User` → `User`. */
    private function lastSegment(string $name): string
    {
        $parts = explode('\\', $name);
        return (string)end($parts);
    }
}
