<?php
declare(strict_types=1);

namespace Phpdup\Normalization;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * AST pass that rewrites recognised database calls into canonical
 * synthetic function-call nodes so equivalent ORM and raw-SQL
 * variants produce identical token streams.
 *
 * **What it does**
 *
 *   - `User::find($id)` / `$em->find(User::class, $id)` /
 *     `DB::table('users')->find($id)` →
 *     `__DB_READ__(__DB_T_users)` (the table arg uses the entity name
 *     when the ORM is class-keyed and the literal table when it's a
 *     query-builder).
 *
 *   - `$pdo->query("SELECT * FROM users WHERE id = ?")` /
 *     `mysqli_query($db, "SELECT * FROM users WHERE id = ?")` /
 *     `pg_query($conn, "SELECT * FROM users WHERE id = $1")` →
 *     `__DB_READ__(__DB_T_users, __DB_V_SELECT, __DB_COLS_*())`.
 *
 *   Every discriminating argument of a synthetic is identifier-shaped
 *   — NAME tokens, never string literals. Aggressive mode erases
 *   literal values to `__STR`, so while the table/verb args were
 *   string-shaped, `User::find()` and `Order::find()` canonicalized
 *   to byte-identical streams: the payload-signature clause below
 *   promised escape from the fabricated type-1 EXACT class for
 *   "same table + verb, different columns", but it never covered
 *   different TABLES — cross-entity EXACTs fabricated freely until
 *   engine-002 re-targeted the args to `__DB_T_<entity>` /
 *   `__DB_V_<VERB>` name tokens, which
 *   {@see \Phpdup\Util\IdentifierIds} deliberately leaves unfolded
 *   (distinct synthetic names survive as distinct — that is the
 *   point). SQL-promoted synthetics additionally carry a **payload
 *   signature**: the third argument is a structural name token
 *   `__DB_COLS_<sorted set>` holding the statement's column set, so
 *   "same table + verb, different columns" lands in the near-duplicate
 *   tiers instead of the fabricated type-1 EXACT class (engine-003
 *   half B); the name is left unterminated (no trailing `__`) as
 *   a shape belt, but that is only best-effort — an adversarial
 *   column literally ending in `__` (e.g. `user__`) re-terminates
 *   it. The guarantee lives parse-side: DbOperationTagger's
 *   synthetic-op fallback validates the parsed segment against the
 *   closed {@see \Phpdup\Normalization\DbOpRegistry::OPS} set, so a
 *   `__DB_COLS_…` name never mints an op tag however it ends
 *   (engine-S18 / engine-020).
 *
 *   - `$user->save()` / `$em->flush()` / `Model::create([...])` →
 *     `__DB_WRITE__(__DB_T_?, ...)` (table inferred from receiver when
 *     possible, "?" otherwise).
 *
 *   - Generic CRUD verbs (`update`, `delete`, `insert`, `fetch`, …)
 *     fold to the matching `__DB_<OP>__` token.
 *
 * **SQL extraction memo (engine-S31 / engine-033)**
 *
 *   The `(verb, table)` extraction and the payload column set are pure
 *   functions of the SQL literal's bytes, yet a duplicate-heavy corpus
 *   re-paid both preg suites on every promoted call in every clone of
 *   the same literal. {@see analyseSql()} now parks each answer in a
 *   bounded per-process memo — the proven `IdentifierIds` static-memo
 *   shape (entry cap + byte cap + reset-on-overflow, memory flat for
 *   long-lived serve/watch processes). The key is content-addressed
 *   (the SQL string itself, so it crosses blocks and blocks' fresh
 *   canonicalizer instances) and — the plan-level ruling — prefixed
 *   with the Config normalization mode: foldStamps-style legs apply in
 *   BOTH numbering modes while other extractors are mode-gated, so
 *   two modes sharing one entry is structurally impossible. Values are
 *   mode-independent today (the extractor is a pure text function), so
 *   every instance may compute under one mode and replay under
 *   another with identical bytes; the mode prefix is the safe law, not
 *   a behaviour dependency. Normalizer.php (out of this step's locks)
 *   does not thread its mode yet, so production runs land in the
 *   {@see MODE_DEFAULT} bucket — disclosed in
 *   reviews/exec/engine-S31.impl.md with the one-line follow-up.
 *
 * **Naming convention**
 *
 * Synthetic calls always use a function-call (`Node\Expr\FuncCall`)
 * with a name beginning `__DB_` — this prefix is treated as a
 * structural keyword by {@see CanonicalizingVisitor::isStructuralFunction()}
 * so subsequent name canonicalisation does **not** rewrite it to
 * `__CALL0`, preserving the op signal in the n-gram fingerprint.
 *
 * **Order of operations**
 *
 * `DbOpCanonicalizer` runs as a **pre-pass** before the main
 * {@see CanonicalizingVisitor}. It mutates the AST in place; the
 * downstream variable / literal / name passes then operate on the
 * rewritten form.
 *
 * **Tagging**
 *
 * After a successful rewrite the canonicalizer attaches a
 * `phpdup.dbOp` attribute to the synthesised node carrying the
 * canonical op (one of the `DbOpRegistry::OP_*` constants). Other
 * subsystems (pattern recognition, behavioural similarity, future
 * trinity-collapse) can read this without re-doing the lookup.
 *
 * **Risk profile**
 *
 * Aggressive — a non-DB `query()` or `find()` method on an unrelated
 * class will still be rewritten. The canonicalizer is therefore
 * gated behind `db_aware: true` (CLI: `--db-aware`) and is **off by
 * default**. Tier-1 AST-only clustering remains the unmodified path.
 *
 * One exception to pure-name matching: the **generic name tier**
 * (`get` / `all` / `save` — the stock METHOD_OPS entries flagged
 * {@see DbOpRegistry::ENTRY_FLAG_GENERIC}, surfaced by
 * {@see DbOpRegistry::genericNameTier()}) is folded only when the
 * call carries DB evidence. Those verbs are
 * ubiquitous on non-DB objects (a cache `store->get()`, a
 * `logger->get()` or a `Cache::get()` facade read are not database
 * reads), and name-only folding of them fabricated EXACT "DB clones"
 * of unrelated code. Evidence arms: a table-literal builder seed
 * anywhere in the receiver chain (`DB::table('users')->…->get()`,
 * `$x->table('users')->get()`), a receiver variable/property whose
 * name is a recognised DB word ({@see DEFAULT_RECEIVER_EVIDENCE_NAMES},
 * extendable via the constructor), or — at a statically-rooted chain
 * or static call — a class whose last segment is itself an evidence
 * name (`Model::where(…)->get()`). A tier name the user re-mapped to
 * a *different* op than the stock classification in the registry
 * bypasses the gate; a verbatim re-statement (what bundled profiles
 * ship) does not. Composer-backed class signals for plain domain
 * models (`User::all()`) are admitted through the constructor seam
 * {@see $extraReceiverEvidenceNames}; wiring a config bucket for them
 * (db_symbols class names) is a booked follow-up that touches files
 * outside this leg's locks, so until it lands such chains stay
 * unfolded — under-folding is lossless, fabrication is not.
 */
final class DbOpCanonicalizer extends NodeVisitorAbstract
{
    /** AST attribute key for the canonical op. */
    public const ATTR_OP = 'phpdup.dbOp';

    /**
     * Canonical op → synthetic token — a CLOSED table (once-210).
     * The fold name used to be string interpolation of the op
     * (`'__DB_' . strtoupper(str_replace('db.', '', $op)) . '__'`),
     * so an arbitrary op string reaching the canonicalizer minted
     * arbitrary node names: `db.cols_x` produced `__DB_COLS_X__`
     * inside the {@see extractColumnSet()} payload-signature
     * namespace, and exotic ops could collide with each other or
     * with the `__MATCH__` structural keyword. With the table — and
     * the registry constructor enum-checking every custom op at its
     * door — exactly these five distinct names are ever produced and
     * the `__DB_COLS_*` space is unreachable through the op door.
     *
     * @var array<string,string>
     */
    private const SYNTH_TOKENS = [
        DbOpRegistry::OP_READ    => '__DB_READ__',
        DbOpRegistry::OP_WRITE   => '__DB_WRITE__',
        DbOpRegistry::OP_DELETE  => '__DB_DELETE__',
        DbOpRegistry::OP_EXECUTE => '__DB_EXECUTE__',
        DbOpRegistry::OP_QUERY   => '__DB_QUERY__',
    ];

    /**
     * Cap on payload-signature members: statements touching more
     * columns than this contribute their first (sorted) {@see
     * MAX_SIGNATURE_COLUMNS} members plus an `n<total>` arity tail —
     * coarse by design, deterministic always (engine-003 half B).
     */
    private const MAX_SIGNATURE_COLUMNS = 12;

    /**
     * Normalization-mode bucket used by every canonicalizer built
     * without an explicit mode (today: {@see Normalizer}, which does not
     * thread its own mode — out of this step's locks, one-line
     * follow-up disclosed in reviews/exec/engine-S31.impl.md). Matches
     * the Config/Normalizer default so the current single-bucket
     * reality literally IS the aggressive-mode bucket; wiring real
     * modes later only adds isolation ({@see analyseSql()}).
     */
    public const MODE_DEFAULT = 'aggressive';

    /**
     * Memo bounds (per process), mirroring {@see \Phpdup\Util\IdentifierIds}
     * verbatim in grammar: checked before each store, reset-on-overflow,
     * byte budget counting the stored keys. Neither bound can affect a
     * value — the memo only decides how many answers are kept.
     */
    private const MEMO_MAX_ENTRIES = 8192;
    private const MEMO_MAX_BYTES = 2_097_152;

    /**
     * `mode . "\0" . sql` → `[extracted (verb, table) tuple or null,
     * payload column set or null]`. The NUL separator is collision-free:
     * mode names are `[a-z]+`, so only the SQL side may contain NUL bytes.
     *
     * @var array<string,array{0:array{0:string,1:string|null}|null,1:string|null}>
     */
    private static array $sqlMemo = [];
    private static int $sqlMemoBytes = 0;

    /**
     * Receiver-name evidence for the generic name tier. Single source
     * is {@see DbOpRegistry::DEFAULT_RECEIVER_EVIDENCE_NAMES} — this
     * alias is kept for the public vocabulary reference and the
     * docblocks that name it (engine-005 lift); it is the *same list*,
     * not a parallel one.
     *
     * @var list<string>
     */
    public const DEFAULT_RECEIVER_EVIDENCE_NAMES = DbOpRegistry::DEFAULT_RECEIVER_EVIDENCE_NAMES;

    /** @var array<string,true> Lower-cased evidence names, ready for isset(). */
    private readonly array $receiverEvidenceNames;

    /**
     * @param list<string> $extraReceiverEvidenceNames Additional receiver
     *                                                 names treated as DB
     *                                                 evidence. Internal
     *                                                 extension seam only:
     *                                                 no config key admits
     *                                                 these yet (a later leg
     *                                                 wires them), so this
     *                                                 is not public API.
     * @param string $normalizationMode The Config normalization mode this
     *                                  canonicalizer runs under ('strict' /
     *                                  'default' / 'aggressive'). Rides in
     *                                  every {@see analyseSql()} memo key so
     *                                  results never cross modes; defaults
     *                                  to {@see MODE_DEFAULT} until
     *                                  Normalizer threads its own.
     */
    public function __construct(
        private readonly DbOpRegistry $registry = new DbOpRegistry(),
        array $extraReceiverEvidenceNames = [],
        private readonly string $normalizationMode = self::MODE_DEFAULT,
    ) {
        $this->receiverEvidenceNames = array_fill_keys(
            array_merge(
                self::DEFAULT_RECEIVER_EVIDENCE_NAMES,
                array_map('strtolower', $extraReceiverEvidenceNames),
            ),
            true,
        );
    }

    /**
     * Apply DB-op canonicalisation to a single AST root (a Block's
     * canonical node).
     *
     * Mutates $root in-place so subsequent normalisation passes see
     * the rewritten form.
     */
    public function apply(Node $root): void
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor($this);
        $traverser->traverse([$root]);
    }

    /**
     * Return type intentionally bare (engine-039, the untyped
     * enterNode/leaveNode convention under the PHP 8.3 floor per
     * AGENTS.md): the previous `?Node\Expr\FuncCall` was
     * narrower than the NodeVisitor contract itself — a latent
     * signature-compatibility trap. A null return is php-parser's "no
     * replacement" signal; the explicit @return names only the parts
     * actually returned so the inherited `null|int|Node|Node[]` union
     * stops leaking into analysis. The rewrite helpers keep their
     * precise types.
     *
     * @return null|Node Replacement node, or null to leave it as-is
     */
    #[\Override]
    public function leaveNode(Node $node)
    {
        // Static call: ClassName::method(...)
        if ($node instanceof Node\Expr\StaticCall && $node->name instanceof Node\Identifier) {
            return $this->rewriteStaticCall($node);
        }

        // Instance call: $x->method(...) and $x?->method(...)
        if (
            ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier
        ) {
            return $this->rewriteMethodCall($node);
        }

        // Function call: foo(...)
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            return $this->rewriteFuncCall($node);
        }

        return null;
    }

    private function rewriteStaticCall(Node\Expr\StaticCall $node): ?Node\Expr\FuncCall
    {
        if (!$node->name instanceof Node\Identifier) {
            return null;
        }
        $op = $this->registry->lookupMethod($node->name->name);
        if ($op === null) {
            return null;
        }
        // Receiver-evidence gate for statics (engine-003 F-2): a bare
        // `Cache::get()` / `Config::get()` facade read carries no more
        // DB signal than an instance `store->get()` — the tier verbs
        // need the same proof here, with the class' last segment as
        // the name-evidence candidate. Non-tier verbs (`User::find()`)
        // keep folding on the registry name alone, as before. Plain
        // model names (`User::all()`) fold once `user` is admitted as
        // evidence via the constructor seam; the config bucket that
        // would feed it automatically is a booked follow-up — see the
        // class docblock.
        if (
            $this->registry->requiresReceiverEvidence($node->name->name)
            && !DbOpRegistry::classSegmentIsEvidence($node->class, $this->receiverEvidenceNames)
        ) {
            return null;
        }
        // For `DB::select("...")`, `DB::statement("...")`, surface the
        // verb + table from the SQL string arg if present.
        if ($op === DbOpRegistry::OP_QUERY || $op === DbOpRegistry::OP_EXECUTE
            || $op === DbOpRegistry::OP_READ) {
            $sqlArg = $this->firstStringArg($node->args);
            if ($sqlArg !== null) {
                [$parsed, $columnSet] = $this->analyseSql($sqlArg);
                if ($parsed !== null) {
                    [$verb, $table] = $parsed;
                    return $this->buildSynthetic(
                        $this->verbToOp($verb),
                        $table,
                        $node->getAttributes(),
                        $verb,
                        $columnSet,
                    );
                }
            }
        }
        $entity = $node->class instanceof Node\Name
            ? $this->lastSegment($node->class->toString())
            : null;
        return $this->buildSynthetic($op, $entity, $node->getAttributes());
    }

    /**
     * @param Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node
     */
    private function rewriteMethodCall(Node\Expr $node): ?Node\Expr\FuncCall
    {
        if (!$node->name instanceof Node\Identifier) {
            return null;
        }
        $methodName = $node->name->name;
        $op = $this->registry->lookupMethod($methodName);
        if ($op === null) {
            return null;
        }

        // Receiver-evidence gate (engine-003): generic CRUD verbs
        // (`get` / `all` / `save`) are ordinary method names on cache
        // stores, loggers and collections — folding them on name alone
        // fabricates EXACT DB clones of non-DB code. Refuse the fold
        // unless the receiver side carries DB evidence (the lifted
        // registry oracle, shared with TrinityCollapser per engine-005).
        if (
            $this->registry->requiresReceiverEvidence($methodName)
            && !DbOpRegistry::hasReceiverEvidence($node, $this->receiverEvidenceNames)
        ) {
            return null;
        }

        // For `query()` / `exec()` / `prepare()` the first string arg
        // is usually raw SQL — promote (verb, table) into the synthetic
        // args so the verb shows up as a token.
        if ($op === DbOpRegistry::OP_QUERY || $op === DbOpRegistry::OP_EXECUTE) {
            $sqlArg = $this->firstStringArg($node->args);
            if ($sqlArg !== null) {
                [$parsed, $columnSet] = $this->analyseSql($sqlArg);
                if ($parsed !== null) {
                    [$verb, $table] = $parsed;
                    return $this->buildSynthetic(
                        $this->verbToOp($verb),
                        $table,
                        $node->getAttributes(),
                        $verb,
                        $columnSet,
                    );
                }
            }
        }

        // Doctrine-style: `$repo->find(User::class, $id)` carries the
        // entity as the first class-const arg. Surface it.
        $entity = $this->extractEntityFromFirstArg($node->args);

        // Builder receivers like `DB::table('users')->where(...)`
        // expose the table name as the first arg of the seed call.
        // Walk the receiver chain to find a `table('...')` literal.
        if ($entity === null) {
            $entity = $this->extractTableFromBuilderChain($node);
        }
        return $this->buildSynthetic($op, $entity, $node->getAttributes());
    }

    private function rewriteFuncCall(Node\Expr\FuncCall $node): ?Node\Expr\FuncCall
    {
        if (!$node->name instanceof Node\Name) {
            return null;
        }
        $name = $node->name->toString();

        // Skip already-canonical synthetic calls so we don't loop.
        if (str_starts_with($name, '__DB_')) {
            return null;
        }

        $op = $this->registry->lookupFunction($name);
        if ($op === null) {
            return null;
        }

        // Extract verb + table from the first SQL-string arg (if any).
        if ($op === DbOpRegistry::OP_QUERY || $op === DbOpRegistry::OP_EXECUTE) {
            $sqlArg = $this->firstStringArg($node->args);
            if ($sqlArg !== null) {
                [$parsed, $columnSet] = $this->analyseSql($sqlArg);
                if ($parsed !== null) {
                    [$verb, $table] = $parsed;
                    return $this->buildSynthetic(
                        $this->verbToOp($verb),
                        $table,
                        $node->getAttributes(),
                        $verb,
                        $columnSet,
                    );
                }
            }
        }

        return $this->buildSynthetic($op, null, $node->getAttributes());
    }

    /**
     * Build the canonical `__DB_<OP>__(__DB_T_table[, __DB_V_VERB[,
     * __DB_COLS_<set>()]])` FuncCall. The op token is a lookup in the
     * closed {@see self::SYNTH_TOKENS} table — never string
     * interpolation — so the five folds are the only names this
     * builder can mint (once-210).
     *
     * The synthetic call deliberately discards user-supplied arguments
     * — the table + (optional) SQL verb + (optional) payload column
     * set is the load-bearing signal for clustering. Keeping arity
     * stable across ORM/raw-SQL variants is the whole point:
     * Eloquent's `User::find($id)` and Doctrine's
     * `$em->find(User::class, $id)` both fold to
     * `__DB_READ__(__DB_T_user)`, regardless of the user-supplied args.
     *
     * @param array<string,mixed> $attrs
     * @param string|null $columnSet Sorted payload column set joined
     *                               with `_` (see
     *                               {@see extractColumnSet()}); rides
     *                               a structural nested call name
     *                               `__DB_COLS_<set>` instead of a
     *                               string literal, because the
     *                               aggressive literal pass erases
     *                               string values to `__STR` — the
     *                               same reason the table/verb args
     *                               are minted as `__DB_T_*` /
     *                               `__DB_V_*` name tokens since
     *                               engine-002. The
     *                               name is left unterminated (no
     *                               trailing `__`) as a shape belt —
     *                               but a member set ending in `__`
     *                               re-terminates it, so the real
     *                               invariant is parse-side:
     *                               {@see \Phpdup\Semantic\DbOperationTagger}
     *                               accepts a `__DB_…__` fallback
     *                               parse only when the segment is
     *                               one of the five registry ops
     *                               (engine-S18 / engine-020); the
     *                               `__DB_COLS_*` space therefore
     *                               mints no op tag at any tail.
     */
    private function buildSynthetic(
        string $op,
        ?string $tableOrEntity,
        array $attrs,
        ?string $verb = null,
        ?string $columnSet = null,
    ): Node\Expr\FuncCall {
        // Fail-fast belt: every op reaching here comes from the
        // registry (enum-checked at its constructor door, once-210)
        // or from verbToOp(); anything outside the table means a
        // caller bypassed the DbOpRegistry contract. Refusing beats
        // minting an off-enum token silently.
        $synthName = self::SYNTH_TOKENS[$op]
            ?? throw new \RuntimeException("DbOpCanonicalizer: op outside the canonical enum: '$op'");

        $synthArgs = [];
        // engine-002 (eng-02): the table rides a NAME token, never a
        // string literal. Aggressive mode erases literal values to
        // `__STR` — a string-shaped table arg deleted the very entity
        // identity the synthetic exists to carry, and `User::find()`
        // vs `Order::find()` canonicalized to byte-identical streams
        // (a fabricated type-1 EXACT across unrelated entities). The
        // name rides the same nested `__DB_`-prefixed zero-arg call
        // the payload signature already uses (the COLS venue — bare
        // Node\Name is not a Node\Expr, so the call wrapper IS the
        // name-shaped mint), and the `__DB_` prefix keeps it verbatim
        // through the aggressive name pass. IdentifierIds
        // deliberately never folds `__DB_T_*` / `__DB_V_*` (distinct
        // synthetic names survive as distinct).
        $synthArgs[] = new Node\Arg(new Node\Expr\FuncCall(
            new Node\Name('__DB_T_' . ($tableOrEntity !== null && $tableOrEntity !== ''
                ? strtolower($tableOrEntity)
                : '?')),
        ));
        if ($verb !== null) {
            $synthArgs[] = new Node\Arg(new Node\Expr\FuncCall(
                new Node\Name('__DB_V_' . strtoupper($verb)),
            ));
        }
        if ($columnSet !== null && $columnSet !== '') {
            $synthArgs[] = new Node\Arg(new Node\Expr\FuncCall(
                new Node\Name('__DB_COLS_' . $columnSet),
            ));
        }

        $call = new Node\Expr\FuncCall(
            new Node\Name($synthName),
            $synthArgs,
            $attrs,
        );
        $call->setAttribute(self::ATTR_OP, $op);
        return $call;
    }

    /**
     * The SQL extraction memo (engine-S31 / engine-033): same literal,
     * same answer, once per (normalization mode, SQL string). A miss
     * pays the two preg families exactly as before — the (verb, table)
     * extraction, and the payload column set ONLY when the extraction
     * succeeded (the pre-memo call sites never ran the column-set pass
     * on an unrecognisable statement; the cold path keeps that shape so
     * first-sight work equals the old work byte for byte). A hit is a
     * single array fetch.
     *
     * @return array{0:array{0:string,1:string|null}|null,1:string|null}
     *         [0] the {@see SqlTableExtractor::extract()} tuple (or null),
     *         [1] the {@see extractColumnSet()} set (null when the tuple
     *             is null or the statement names no columns).
     */
    private function analyseSql(string $sql): array
    {
        return self::$sqlMemo[$this->normalizationMode . "\0" . $sql]
            ?? $this->rememberSql($sql);
    }

    /**
     * Cold path of {@see analyseSql()}: compute, then bound the memo
     * before storing — the exact `IdentifierIds` reset-on-overflow
     * grammar (entry cap OR byte cap clears the whole table first), so
     * storage is flat across long-lived processes while the small hot
     * SQL set of a burst is fully absorbed.
     *
     * @return array{0:array{0:string,1:string|null}|null,1:string|null}
     */
    private function rememberSql(string $sql): array
    {
        $key = $this->normalizationMode . "\0" . $sql;
        $parsed = SqlTableExtractor::extract($sql);
        $entry = [$parsed, $parsed === null ? null : $this->extractColumnSet($sql)];

        if (count(self::$sqlMemo) >= self::MEMO_MAX_ENTRIES || self::$sqlMemoBytes >= self::MEMO_MAX_BYTES) {
            self::$sqlMemo = [];
            self::$sqlMemoBytes = 0;
        }
        self::$sqlMemoBytes += strlen($key);

        return self::$sqlMemo[$key] = $entry;
    }

    /**
     * Coarse payload signature for SQL-promoted synthetics
     * (engine-003 half B): the sorted, de-duplicated, lower-cased set
     * of column identifiers a raw statement explicitly names —
     * INSERT/REPLACE column lists, SET assignment targets and SELECT
     * projection terms. `null` when the statement names none (e.g.
     * `DELETE FROM …`, `SET NAMES …`), which keeps the synthetic's
     * shape identical to the pre-signature form for payload-less
     * statements.
     *
     * Two clones on the same table+verb that touch different columns
     * then produce different canonical streams — near-duplicate
     * territory — instead of the fabricated type-1 EXACT class the
     * finding repros. Two spellings of the same column set (case,
     * order, backtick quoting, `t.` qualification) stay identical, so
     * genuine same-payload clones still cluster.
     *
     * Deliberately coarse: WHERE predicates are ignored, `*` is one
     * member, expressions reduce to their leading identifier, and
     * more than {@see MAX_SIGNATURE_COLUMNS} members are truncated to
     * the alphabetically-first slice plus an `n<total>` arity tail
     * (payloads sharing the first slice and total collide — a known,
     * accepted coarseness). Members join with `_`, so a single column
     * literally named `credits_updated` aliases the set
     * {credits, updated}; another accepted coarseness. Likewise the
     * MySQL `INSERT … ON DUPLICATE KEY UPDATE` clause: source (2)
     * keys on the `SET` keyword, so upsert assignment columns are
     * not collected and `…(a,b) VALUES … ON DUPLICATE KEY UPDATE c
     * = 3` carries only the insert list `a_b` — ODKU-differing twins
     * keep folding EXACT (third accepted coarseness; pinned by
     * testOnDuplicateKeyUpdateColumnsAreOutsideTheSignature in
     * DbOpCanonicalizerTest, so widening the clause into the set
     * later is a deliberate, pin-noticing act — engine-S06b r1
     * LOW-1).
     */
    private function extractColumnSet(string $sql): ?string
    {
        /** @var array<string,true> $cols */
        $cols = [];

        // 1) INSERT/REPLACE `(c1, c2, …)` list. The `(?!values)` guard
        //    stops the no-column-list form `INSERT INTO t VALUES (…)`
        //    from reading its VALUES tuple as the list.
        if (
            preg_match(
                '/\b(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?(?:INTO\s+)?(?!values\b)[^\s(]+\s*\(([^()]*)\)/i',
                $sql,
                $m
            ) === 1
        ) {
            foreach (explode(',', $m[1]) as $part) {
                $id = self::signatureColumn($part);
                if ($id !== null) {
                    $cols[$id] = true;
                }
            }
        }

        // 2) SET assignment targets — the identifier left of each `=`
        //    between SET and WHERE. Covers `UPDATE … SET` and the
        //    MySQL `INSERT … SET` variant. The MySQL `INSERT … ON
        //    DUPLICATE KEY UPDATE` clause carries no `SET` keyword and
        //    is therefore out of scope — documented boundary above.
        if (preg_match('/\bSET\b(.*?)(?=\bWHERE\b|$)/is', $sql, $m) === 1) {
            if (preg_match_all('/(`?[A-Za-z_][A-Za-z0-9_`"]*(?:\s*\.\s*`?[A-Za-z_][A-Za-z0-9_`"]*)?)\s*=(?!=)/', $m[1], $mm) > 0) {
                foreach ($mm[1] as $part) {
                    $id = self::signatureColumn($part);
                    if ($id !== null) {
                        $cols[$id] = true;
                    }
                }
            }
        }

        // 3) SELECT projection list — between SELECT (after an
        //    optional modifier) and the first FROM. The first
        //    `SELECT … FROM` span in the statement (the outer
        //    projection, or the first sub-query's when there is no
        //    outer one) joins the set; coarse.
        if (
            preg_match(
                '/\bSELECT\s+(?:DISTINCT\s+|HIGH_PRIORITY\s+|SQL_CALC_FOUND_ROWS\s+)?(.*?)\s+FROM\s/is',
                $sql,
                $m
            ) === 1
        ) {
            foreach (explode(',', $m[1]) as $part) {
                $id = self::projectionColumn($part);
                if ($id !== null) {
                    $cols[$id] = true;
                }
            }
        }

        if ($cols === []) {
            return null;
        }

        $set = array_keys($cols);
        sort($set, SORT_STRING);
        $total = count($set);
        if ($total > self::MAX_SIGNATURE_COLUMNS) {
            $set   = array_slice($set, 0, self::MAX_SIGNATURE_COLUMNS);
            $set[] = 'n' . $total;
        }
        return implode('_', $set);
    }

    /**
     * Bare column identifier from one raw SQL fragment: trims, strips
     * every backtick/`"`/`[]` quoting layer from each dotted segment,
     * reduces a dotted name to its last segment, lower-cases. Null
     * when the fragment is not a plain (possibly qualified, possibly
     * quoted) identifier.
     */
    private static function signatureColumn(string $raw): ?string
    {
        // Identifier quoting is removed per-segment so `` `u`.`col` ``
        // and `u.col` and `col` all reduce to `col`.
        $unquoted = str_replace(['`', '"', '[', ']'], '', trim($raw));
        if ($unquoted === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\s*\.\s*[A-Za-z_][A-Za-z0-9_]*)*$/', $unquoted) !== 1) {
            return null;
        }
        $segments = preg_split('/\s*\.\s*/', $unquoted) ?: [$unquoted];
        return strtolower((string) end($segments));
    }

    /**
     * Signature member for one SELECT projection term: `*` and
     * `t.*` collapse to `*`; an `AS alias` tail is dropped; a plain
     * (qualified) identifier contributes its last segment; anything
     * else (function calls, expressions) contributes its first
     * identifier, so `COUNT(*)` reads as `count`. Null only when the
     * term holds no identifier at all (a bare number).
     */
    private static function projectionColumn(string $part): ?string
    {
        $part = trim($part);
        if ($part === '') {
            return null;
        }
        if ($part === '*' || preg_match('/[`A-Za-z_][A-Za-z0-9_`]*\s*\.\s*\*$/', $part) === 1) {
            return '*';
        }
        $part = (string) preg_replace('/\s+AS\s+\S+$/i', '', $part);
        $bare = self::signatureColumn($part);
        if ($bare !== null) {
            return $bare;
        }
        if (preg_match('/[A-Za-z_][A-Za-z0-9_]*/', $part, $m) === 1) {
            return strtolower($m[0]);
        }
        return null;
    }

    /**
     * For Doctrine-style entity-class methods, the first arg may be a
     * class-const fetch (`User::class`) or a string literal table name.
     * Surface it as the entity and let the caller drop it from the
     * synthetic args.
     *
     * Call args are typed as php-parser 5.9 declares them — a key-
     * unspecified array of Arg|VariadicPlaceholder|ArgPlaceholder. A
     * placeholder is not an entity and the Arg guard below already
     * returns null for it (and for a missing 0 key).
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
            // Common in DB::table('users') / repo->getRepository('User').
            return $first->value->value;
        }
        return null;
    }

    /**
     * Walk the left-hand chain of a method call looking for the
     * table/entity seed that started the builder chain.
     *
     * Three seed forms are recognised:
     *
     *   1. `DB::table('users')` → `'users'` (literal first arg of the
     *      method whose name is `table`, `from`, or `into`).
     *   2. `Model::where(...)` / `Model::query()` → `'Model'` (last
     *      segment of the static-call class name, used when no
     *      explicit table seed appears earlier in the chain).
     *   3. None — returns null (the caller falls back to `'?'`).
     *
     * The walker traverses at most ~10 levels to avoid pathological
     * deep chains, and stops as soon as a non-call receiver is hit.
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
                // No literal table seed; surface the class name as the entity.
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

    // Receiver-evidence judgement lives in the lifted oracle
    // (DbOpRegistry::hasReceiverEvidence() / classSegmentIsEvidence(),
    // engine-005) so TrinityCollapser shares one definition; this
    // class supplies the instance-side evidence set (defaults +
    // constructor seam) at the two gate call sites.

    /**
     * Return the SQL extracted from the first scalar-string-like
     * argument, or null. Recognises:
     *
     *   - `Node\Scalar\String_` — the common case, single/double-quoted.
     *   - `Node\Scalar\InterpolatedString` — `"SELECT * FROM x WHERE
     *     id = {$id}"` joins its literal parts so the verb/table
     *     extractor still gets a usable shape.
     *   - `Node\Expr\BinaryOp\Concat` of strings — common in
     *     `'SELECT * FROM ' . $table` patterns; we recover the static
     *     prefix.
     *
     * The list is typed as php-parser 5.9 declares call args — key-
     * unspecified array of Arg|VariadicPlaceholder|ArgPlaceholder. Only
     * real Args carry a value; the `!instanceof Arg` skip below already
     * ignores both placeholder kinds.
     *
     * @param array<array-key,Node\Arg|Node\VariadicPlaceholder|Node\ArgPlaceholder> $args
     */
    private function firstStringArg(array $args): ?string
    {
        foreach ($args as $arg) {
            if (!$arg instanceof Node\Arg) {
                continue;
            }
            $extracted = $this->staticTextFromExpr($arg->value);
            if ($extracted !== null) {
                return $extracted;
            }
        }
        return null;
    }

    /**
     * Recover the static-text portion of a string-shaped expression
     * for downstream SQL parsing. Interpolated holes are replaced
     * with a placeholder marker so the SqlTableExtractor's identifier
     * regex still skips past them cleanly.
     */
    private function staticTextFromExpr(Node\Expr $expr): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }
        if ($expr instanceof Node\Scalar\InterpolatedString) {
            $out = '';
            foreach ($expr->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart) {
                    $out .= $part->value;
                } else {
                    $out .= ' ? ';
                }
            }
            return $out;
        }
        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            $left  = $this->staticTextFromExpr($expr->left);
            $right = $this->staticTextFromExpr($expr->right);
            if ($left === null && $right === null) {
                return null;
            }
            return ($left ?? ' ? ') . ($right ?? ' ? ');
        }
        return null;
    }

    /** Map a SQL verb to the canonical op constant. */
    private function verbToOp(string $verb): string
    {
        return match (strtoupper($verb)) {
            'SELECT'             => DbOpRegistry::OP_READ,
            'INSERT', 'REPLACE'  => DbOpRegistry::OP_WRITE,
            'UPDATE'             => DbOpRegistry::OP_WRITE,
            'DELETE', 'TRUNCATE' => DbOpRegistry::OP_DELETE,
            default              => DbOpRegistry::OP_QUERY,
        };
    }

    /** `App\Models\User` → `User`. */
    private function lastSegment(string $name): string
    {
        $parts = explode('\\', $name);
        return (string)end($parts);
    }
}
