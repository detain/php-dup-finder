<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use PhpParser\Node;
use Phpdup\Clustering\Cluster;

/**
 * Tags clusters whose shape matches well-known refactor archetypes.
 *
 * Tags are advisory — they don't change clustering, just add a one-line
 * label in the report so a human can recognize "ah, this is a strategy
 * pattern" without staring at the AST.  They do feed
 * SafetyScorer::TAG_DELTAS and surface as user-visible pattern claims
 * (JSON `pattern_tags`, CLI/HTML chips), so every tag must be backed by
 * evidence, never by the mere absence of an AST.
 *
 * AST policy (output-021 fail-closed law): detectors fall into two
 * families.  *Name-based* detectors read only metadata that survives
 * lazy parsing — class name, method name, file path, namespace, hole
 * kinds — and work whether or not member ASTs are loaded.  *AST-based*
 * detectors inspect statement shape and refuse to tag members whose
 * AST was never materialised (`$m->ast === null` → no evidence → no
 * tag, exactly like the `continue`-on-null guard used elsewhere).
 *
 * Traversal policy (output-042): AST-based detectors do not run their
 * own NodeFinder walks.  tag() collects each loaded member AST ONCE
 * into a {@see MemberFacts} struct ({@see collectFacts()}), and every
 * AST-based detector is a lookup over those structs.  The collecting
 * walk visits nodes in the same document order the replaced NodeFinder
 * traversals used, so verdicts — and where they short-circuit — are
 * byte-identical to the old ~15-traversals-per-cluster code.  The
 * structs also serve {@see \Phpdup\Architecture\Analyzers\SolidAnalyzer}
 * (same file, one shared collector per the plan).
 *
 * Memo policy (output-S13, php-dup-finder-output-014): that shared
 * collector used to WALK the same member AST twice per report run —
 * once from tag() (Refactor stage), once from violatesSrp() (Report
 * stage).  collectFacts now rides a run-scoped memo keyed by AST
 * object IDENTITY, so one walk serves every reader in the window
 * ({@see beginRun()}).  Determinism law inherited from
 * {@see \Phpdup\Reporting\ClusterScope}: fresh per run, never static
 * across runs — and the keys are WeakMap object references, never
 * bare spl_object_id ints, because Block::$ast is public-mutable and
 * a lazy reload can re-attach a different tree (see the property
 * docblock for why identity keying makes that structurally safe).
 * The struct also carries the lower-cased call-name rosters
 * (output-S18): fixed-vocabulary detectors scan THOSE with
 * str_contains/str_starts_with, so every lower-casing happens once
 * inside the collected walk, never per detector call.
 *
 * Full tag inventory, matching what tag() emits:
 *
 *   --- hole-shape based (no AST needed) ---
 *   config-driven         — only literal holes; a pure values-vary case
 *   strategy              — single 'name' or 'call' hole; rest of body
 *                           identical
 *   optional-segments     — at least one 'optional_block' hole
 *
 *   --- name-based (no AST needed) ---
 *   crud-handler          — a whole name segment (camel/snake split)
 *                           equals a CRUD verb: create/read/update/
 *                           delete, insert/select/remove/fetch/find
 *   controller-action     — class ends in `Controller` or file lives
 *                           under Http/Controllers/ or Controller/
 *   migration             — file under migrations/ and member `up`/`down`
 *   eloquent-model        — namespace under \Models\, class not a
 *                           controller/repository
 *   repository-method     — class ends in `Repository`, member name
 *                           starts with a repository verb
 *   event-listener        — class ends in Listener/Subscriber/EventHandler
 *   service-provider      — class ends in ServiceProvider/Bundle, member
 *                           register/boot/build/configure
 *
 *   --- AST-based (require loaded member ASTs) ---
 *   validation-chain      — sequence of if-then-throw or if-then-return
 *                           followed by a success path
 *   sql-builder           — string concatenation feeding a
 *                           query|prepare|exec|fetch call, or a
 *                           literal holding a real SQL statement
 *                           (uppercase verb + FROM/INTO <table> — not
 *                           English prose that merely contains "from")
 *   state-machine         — switch/match over a state whose literal arms
 *                           share one body shape, varying only by the
 *                           state discriminator (≥2 literal arms)
 *   query-builder-chain   — body calls createQueryBuilder/getQueryBuilder
 *                           or a static table()/query() entrypoint
 *   loop-map              — foreach whose body appends to an accumulator
 *                           array (array_map-shaped)
 *   loop-filter           — foreach starting with `if (...) continue`
 *   sql-query             — a string literal starting with a SQL verb
 *   http-call             — an HTTP-shaped call (verb MethodCall with
 *                           args, or curl_/wp_remote_/file_get_contents)
 *                           whose own arguments carry the URL
 *   error-handler         — try/catch whose catch body logs, rethrows,
 *                           or returns
 *   builder-chain         — ≥3 chained method calls on one head
 *   container-registration — a register/boot/configure-named method
 *                           whose body actually calls bind/set/register/
 *                           singleton/instance/extend/autowire
 *   db-op                 — __DB_*__ synthetic calls or nodes carrying
 *                           the phpdup.dbOp attribute
 *   trivial-accessor      — a member's whole body is a single
 *                           `return $var->prop;` (or the arrow-function
 *                           equivalent) — DTO getter boilerplate
 *                           (engine-057)
 */
final class PatternRecognizer
{
    /**
     * Run-scoped facts memo (output-S13): member-AST object → the
     * MemberFacts struct computed from it, ONE walk per AST per report
     * run however many readers (tag() detectors, SolidAnalyzer) ask.
     *
     * Keyed by AST object IDENTITY through a WeakMap — deliberately not
     * by a bare spl_object_id int: ids are recycled by the garbage
     * collector, so an id-keyed store could serve the OLD tree's facts
     * to a freshly parsed tree that reuses the number (exactly the
     * lazy-reload hazard Block::$ast's public mutability allows —
     * BlockAstLoader::resolve re-attaches a NEW parse-tree object each
     * time it reloads, so a replaced AST is a new key by construction,
     * and a dropped key's entry disappears with the object).  WeakMap
     * keys are WEAK — the memo never keeps an AST alive (output-024:
     * the earlier comment stated the inverse; a map entry always dies
     * with its key).  The map holds the VALUES strongly, and even a
     * member AST that is itself a collected node — the structural
     * if/try/switch/foreach/match block kinds store their root in the
     * rosters — does not pin its entry: WeakMap is an ephemeron table,
     * so a value's reference to its own key never retains the key.
     * Behaviour is safe either way:
     * inside a window every collected AST is itself held by a live
     * Block, and should one drop its tree before the run ends the
     * memo merely loses a cache line — a later collectFacts recomputes
     * for whatever object is attached then, verdict unchanged.  The
     * whole map is swapped on beginRun(), so nothing survives a
     * run/watch boundary.  Null outside every window (ClusterScope
     * posture): reads then compute fresh and attach nothing.
     *
     * @var \WeakMap<Node, MemberFacts>|null
     */
    private static ?\WeakMap $factsMemo = null;

    /** Actual collectFacts walks computed since the window opened. */
    private static int $factsWalkCount = 0;

    /**
     * Shortest literal-SQL verb in the fixed vocabularies the detectors
     * scan (SELECT).  A string shorter than this can carry no SQL verb
     * at all, so both literal scans — the builder arm's regex pair and
     * the anchored query check — skip it outright (output-S18 length
     * guard: kill the regex tax on short literals that can never match).
     */
    private const MIN_SQL_LITERAL_LEN = 6;

    /**
     * Constructing the recognizer opens a fresh memo window.  Every
     * serial report run constructs exactly one instance when the
     * Refactor stage pumps (RefactorStage::iterSerial), and each
     * parallel refactor batch constructs one inside the worker
     * (RefactorWorker::process) — the constructor is therefore a real
     * per-run boundary, which keeps the reset seam inside this file
     * instead of requiring an edit to the stage drivers.
     */
    public function __construct()
    {
        self::beginRun();
    }

    /**
     * Open a fresh run window: swap in an empty memo and zero the walk
     * counter (the ClusterScope determinism law — see the class
     * docblock).  Called by the constructor; public so tests and any
     * future run-boundary seam can invalidate explicitly.  Calling it
     * again discards ALL memoized facts — the next read recomputes
     * from the AST as it is NOW.
     */
    public static function beginRun(): void
    {
        self::$factsMemo      = new \WeakMap();
        self::$factsWalkCount = 0;
    }

    /**
     * Honest observability counter: number of facts walks actually
     * computed since the current run window opened (reset by
     * beginRun(); since process start when no window has been
     * opened).  Increments ONLY inside computeFacts(), so the memo's
     * whole point — one walk per distinct member AST across tag() and
     * SolidAnalyzer, never two — is measurable through it and a
     * vacuous always-zero or always-grow read is impossible while the
     * PatternRecognizerTest pins stay green.
     */
    public static function factWalks(): int
    {
        return self::$factsWalkCount;
    }

    public function tag(Cluster $cluster): void
    {
        // One collecting walk per loaded member; null marks an unloaded
        // AST (fail-closed family: AST-based detectors skip that member).
        $facts = [];
        foreach ($cluster->members as $i => $m) {
            $facts[$i] = $m->ast === null ? null : self::collectFacts($m->ast);
        }

        $tags = [];
        if ($this->isConfigDriven($cluster)) {
            $tags[] = 'config-driven';
        }
        if ($this->isStrategy($cluster)) {
            $tags[] = 'strategy';
        }
        if ($this->isCrudHandler($cluster)) {
            $tags[] = 'crud-handler';
        }
        if ($this->isValidationChain($cluster, $facts)) {
            $tags[] = 'validation-chain';
        }
        if ($this->isSqlBuilder($cluster, $facts)) {
            $tags[] = 'sql-builder';
        }
        if ($this->isStateMachine($cluster, $facts)) {
            $tags[] = 'state-machine';
        }
        if ($this->hasOptionalSegments($cluster)) {
            $tags[] = 'optional-segments';
        }
        // Framework-aware tags (IX.A). Inferred from qualified-name
        // patterns + member naming, so the name-based ones work even
        // when the cluster members have unloaded ASTs.
        if ($this->isControllerAction($cluster)) {
            $tags[] = 'controller-action';
        }
        if ($this->isMigration($cluster)) {
            $tags[] = 'migration';
        }
        if ($this->isEloquentModel($cluster)) {
            $tags[] = 'eloquent-model';
        }
        if ($this->isRepositoryMethod($cluster)) {
            $tags[] = 'repository-method';
        }
        if ($this->isEventListener($cluster)) {
            $tags[] = 'event-listener';
        }
        if ($this->isServiceProvider($cluster)) {
            $tags[] = 'service-provider';
        }
        if ($this->isQueryBuilderChain($cluster, $facts)) {
            $tags[] = 'query-builder-chain';
        }
        // I.A.2-7: domain-pattern tags (loop / SQL / HTTP / error / builder / DI).
        if ($this->isLoopMap($cluster, $facts)) {
            $tags[] = 'loop-map';
        }
        if ($this->isLoopFilter($cluster, $facts)) {
            $tags[] = 'loop-filter';
        }
        if ($this->isSqlQuery($cluster, $facts)) {
            $tags[] = 'sql-query';
        }
        if ($this->isHttpCall($cluster, $facts)) {
            $tags[] = 'http-call';
        }
        if ($this->isErrorHandler($cluster, $facts)) {
            $tags[] = 'error-handler';
        }
        if ($this->isBuilderChain($cluster, $facts)) {
            $tags[] = 'builder-chain';
        }
        if ($this->isContainerRegistration($cluster, $facts)) {
            $tags[] = 'container-registration';
        }
        if ($this->isDbOp($cluster, $facts)) {
            $tags[] = 'db-op';
        }
        if ($this->isTrivialAccessor($cluster, $facts)) {
            $tags[] = 'trivial-accessor';
        }
        $cluster->patternTags = $tags;
    }

    private function hasOptionalSegments(Cluster $cluster): bool
    {
        foreach ($cluster->holes as $h) {
            if ($h->kind === 'optional_block') {
                return true;
            }
        }
        return false;
    }

    private function isConfigDriven(Cluster $cluster): bool
    {
        if (!$cluster->holes) {
            return false;
        }
        foreach ($cluster->holes as $h) {
            if ($h->kind !== 'literal') {
                return false;
            }
        }
        return true;
    }

    private function isStrategy(Cluster $cluster): bool
    {
        if (count($cluster->holes) !== 1) {
            return false;
        }
        return in_array($cluster->holes[0]->kind, ['name', 'call'], true);
    }

    private function isCrudHandler(Cluster $cluster): bool
    {
        $verbs = ['create', 'read', 'update', 'delete', 'insert', 'select', 'remove', 'fetch', 'find'];
        foreach ($cluster->members as $m) {
            // Whole-segment match only: a camel/snake name segment must BE
            // the verb. Bare substring matching tagged thread() as "read",
            // preselect() as "select" and prefetch() as "fetch" (output-021).
            foreach (self::nameSegments((string)$m->name) as $segment) {
                if (in_array($segment, $verbs, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Split a member name into lower-cased identifier segments at
     * camelCase humps and underscores, so word boundary checks become
     * exact segment equality ("findById" → find, by, id).
     *
     * @return list<string>
     */
    private static function nameSegments(string $name): array
    {
        $parts = preg_split('/(?<=[a-z0-9])(?=[A-Z])|_/', $name) ?: [];
        $out   = [];
        foreach ($parts as $p) {
            $p = strtolower($p);
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** @param array<int,?MemberFacts> $facts */
    private function isValidationChain(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            if (count($f->ifs) < 2) {
                continue;
            }
            $allShortCircuit = true;
            foreach ($f->ifs as $if) {
                $stmts = $if->stmts;
                $last = end($stmts);
                if (!$last) { $allShortCircuit = false; break; }
                // PHP-Parser 5 only has Node\Expr\Throw_ wrapped in Stmt\Expression — Stmt\Throw_ no longer exists.
                if (!($last instanceof Node\Stmt\Return_)
                    && !($last instanceof Node\Stmt\Expression && $last->expr instanceof Node\Expr\Throw_)
                ) {
                    $allShortCircuit = false; break;
                }
            }
            if ($allShortCircuit) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int,?MemberFacts> $facts */
    private function isSqlBuilder(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            // The old /(query|prepare|exec|fetch)/i per-name regex (output-027):
            // a SUBSTRING scan by design — executeQuery and a qualified
            // \DBAL\prepare carry a keyword without being one. The
            // lower-cased rosters ride the memoized facts (output-S18),
            // and str_contains over ASCII keywords replicates PCRE's /i
            // substring match byte-for-byte. Do NOT word-boundary this.
            $hasQueryCall = false;
            foreach ($f->lowerMethodNames as $name) {
                if (self::nameCarriesSqlVerb($name)) { $hasQueryCall = true; break; }
            }
            if (!$hasQueryCall) {
                foreach ($f->lowerFuncNames as $name) {
                    if (self::nameCarriesSqlVerb($name)) { $hasQueryCall = true; break; }
                }
            }
            if ($f->hasConcat && $hasQueryCall) {
                return true;
            }

            // Second arm: a literal holding an actual SQL statement —
            // an uppercase verb plus a FROM/INTO <table> token. A bare
            // keyword anywhere in a string is English prose, not SQL
            // ("loaded from cache" used to qualify; output-021). These
            // two regexes test real character classes (\b, \s+, \w*) so
            // they stay — but a literal shorter than the shortest verb
            // can never match either, and the length guard skips it
            // without compiling anything (output-S18).
            foreach ($f->strings as $value) {
                if (strlen($value) < self::MIN_SQL_LITERAL_LEN) {
                    continue;
                }
                if (preg_match('/\b(SELECT|INSERT|UPDATE|DELETE)\b/', $value)
                    && preg_match('/\b(FROM|INTO)\s+[A-Za-z_]\w*/', $value)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Fixed-vocabulary half of the old isSqlBuilder regex: does one
     * already-lower-cased call name contain a persistence keyword as a
     * substring? Same four keywords, same anywhere-in-name semantics —
     * only the regex engine left (output-S18).
     */
    private static function nameCarriesSqlVerb(string $lowerName): bool
    {
        static $keywords = ['query', 'prepare', 'exec', 'fetch'];
        foreach ($keywords as $keyword) {
            if (str_contains($lowerName, $keyword)) {
                return true;
            }
        }
        return false;
    }

    /**
     * State-machine: a switch/match whose arms are state literals and
     * whose bodies share one shape, varying only by the state
     * discriminator. Presence of any switch alone is NOT evidence —
     * tagging it lied about unconditionally-shaped members (output-021).
     *
     * Requirements per switch/match:
     *  - at least two arms whose condition is a state literal
     *    (string/int/float scalar or a constant fetch);
     *  - every non-default arm body has the same structural signature
     *    once literal values are abstracted (default/else arms may
     *    differ — a catch-all is not a state).
     *
     * Fallthrough cases (`case 1: case 2: body;`) share their successor's
     * body and are not counted as arms, so such switches go untagged —
     * a conservative under-claim (output-021).
     *
     * @param array<int,?MemberFacts> $facts
     */
    private function isStateMachine(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }

            foreach ($f->switches as $sw) {
                $arms = [];
                foreach ($sw->cases as $case) {
                    if ($case->cond === null) {
                        continue; // default arm: not a state
                    }
                    if (!self::isStateLiteral($case->cond)) { $arms = []; break; }
                    $arms[] = self::signatureOf($case->stmts);
                }
                if (count($arms) >= 2 && count(array_unique($arms)) === 1) {
                    return true;
                }
            }

            foreach ($f->matches as $mt) {
                $arms = [];
                foreach ($mt->arms as $arm) {
                    // v5 MatchArm: default arm has conds === null; empty array
                    // also means "no state discriminator" — neither is a state.
                    if (!$arm->conds) {
                        continue;
                    }
                    $literals = true;
                    foreach ($arm->conds as $cond) {
                        if (!self::isStateLiteral($cond)) { $literals = false; break; }
                    }
                    if (!$literals) { $arms = []; break; }
                    $arms[] = self::signatureOf($arm->body);
                }
                if (count($arms) >= 2 && count(array_unique($arms)) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /** A switch/match arm condition that identifies a state value. */
    private static function isStateLiteral(Node $n): bool
    {
        return $n instanceof Node\Scalar
            || $n instanceof Node\Expr\ConstFetch
            || ($n instanceof Node\Expr\ClassConstFetch && $n->name instanceof Node\Identifier);
    }

    /**
     * Structural signature of a node subtree: node classes, child names
     * and structure — literal STATE values (scalars, constant fetches)
     * collapse to a placeholder so arms that differ only by their
     * discriminator hash equal.
     *
     * @param Node|Node[] $nodes
     */
    private static function signatureOf(Node|array $nodes): string
    {
        if ($nodes instanceof Node) {
            return self::signatureOfNode($nodes);
        }
        $out = '';
        foreach ($nodes as $n) {
            $out .= self::signatureOfNode($n);
        }
        return $out;
    }

    private static function signatureOfNode(Node $n): string
    {
        if ($n instanceof Node\Scalar) {
            return 'LIT';
        }
        if ($n instanceof Node\Expr\ConstFetch
            || ($n instanceof Node\Expr\ClassConstFetch && $n->name instanceof Node\Identifier)) {
            return 'LIT';
        }
        $parts = [get_class($n)];
        foreach ($n->getSubNodeNames() as $name) {
            $value = $n->{$name};
            $parts[] = $name . '=' . self::signatureOfValue($value);
        }
        return '(' . implode(' ', $parts) . ')';
    }

    private static function signatureOfValue(mixed $v): string
    {
        if ($v instanceof Node) {
            return self::signatureOfNode($v);
        }
        if (is_array($v)) {
            $out = '';
            foreach ($v as $item) {
                $out .= self::signatureOfValue($item);
            }
            return '[' . $out . ']';
        }
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return (string)$v;
        }
        return 'x';
    }

    /**
     * Controller-action: any member's class name ends in `Controller`
     * (or carries a `Controller\` namespace segment) OR its file path
     * contains `Http/Controllers/` (Laravel) / `Controller/` (Symfony).
     * Name-based only — no member-name verb check exists (output-024:
     * the old docblock promised a typical-action-verb screen; the code
     * has never looked at member names).
     */
    private function isControllerAction(Cluster $cluster): bool
    {
        foreach ($cluster->members as $m) {
            $cls = (string)$m->class;
            if (str_ends_with($cls, 'Controller') || str_contains($cls, 'Controller\\')) {
                return true;
            }
            $f = $m->file;
            if (str_contains($f, '/Http/Controllers/') || str_contains($f, '/Controller/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Migration: file path contains `database/migrations/` (Laravel) or
     * `Migrations/` (Symfony Doctrine), and the cluster member is named
     * `up` or `down`.
     */
    private function isMigration(Cluster $cluster): bool
    {
        foreach ($cluster->members as $m) {
            $f = $m->file;
            $mIsMigrationFile = str_contains($f, '/migrations/')
                || str_contains($f, '/Migrations/');
            if (!$mIsMigrationFile) {
                continue;
            }
            $name = (string)$m->name;
            if ($name === 'up' || $name === 'down') {
                return true;
            }
        }
        return false;
    }

    /**
     * Eloquent model: namespace ends in \\Models\\ (Laravel convention)
     * AND the class name doesn't look like a controller/repository.
     */
    private function isEloquentModel(Cluster $cluster): bool
    {
        foreach ($cluster->members as $m) {
            $ns = (string)$m->namespace;
            if (str_ends_with($ns, '\\Models') || str_contains($ns, '\\Models\\')) {
                $cls = (string)$m->class;
                if (!str_ends_with($cls, 'Controller') && !str_ends_with($cls, 'Repository')) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Repository method: class name ends in `Repository` and the member
     * name is a typical repository verb (find/get/save/delete/count).
     */
    private function isRepositoryMethod(Cluster $cluster): bool
    {
        $verbs = ['find', 'get', 'save', 'delete', 'remove', 'count', 'fetch'];
        foreach ($cluster->members as $m) {
            $cls = (string)$m->class;
            if (!str_ends_with($cls, 'Repository')) {
                continue;
            }
            $name = strtolower((string)$m->name);
            foreach ($verbs as $v) {
                if (str_starts_with($name, $v)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Event listener / subscriber: class ends in `Listener`,
     * `Subscriber`, or `EventHandler`. Member name typically `handle`.
     */
    private function isEventListener(Cluster $cluster): bool
    {
        foreach ($cluster->members as $m) {
            $cls = (string)$m->class;
            if (str_ends_with($cls, 'Listener')
                || str_ends_with($cls, 'Subscriber')
                || str_ends_with($cls, 'EventHandler')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Service provider: class name ends in `ServiceProvider` (Laravel)
     * or `Bundle` (Symfony). Member typically `register` / `boot` /
     * `build`.
     */
    private function isServiceProvider(Cluster $cluster): bool
    {
        foreach ($cluster->members as $m) {
            $cls = (string)$m->class;
            if (!str_ends_with($cls, 'ServiceProvider')
                && !str_ends_with($cls, 'Bundle')
            ) {
                continue;
            }
            $name = (string)$m->name;
            if (in_array($name, ['register', 'boot', 'build', 'configure'], true)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int,?MemberFacts> $facts */
    private function isLoopMap(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->foreaches as $foreach) {
                foreach ($foreach->stmts as $s) {
                    if ($s instanceof Node\Stmt\Expression
                        && $s->expr instanceof Node\Expr\Assign
                        && $s->expr->var instanceof Node\Expr\ArrayDimFetch
                    ) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** @param array<int,?MemberFacts> $facts */
    private function isLoopFilter(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->foreaches as $foreach) {
                $first = $foreach->stmts[0] ?? null;
                if ($first instanceof Node\Stmt\If_) {
                    foreach ($first->stmts as $s) {
                        if ($s instanceof Node\Stmt\Continue_) {
                            return true;
                        }
                    }
                }
            }
        }
        return false;
    }

    /**
     * SQL query: any string literal in the body that looks like SQL.
     * (Stronger than isSqlBuilder; doesn't require concat or prepare.)
     *
     * The old `'/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i'` per-
     * literal regex (output-027) is gone, replaced by the isHttpCall
     * str_starts_with idiom over a fixed lower-cased vocabulary — with
     * the regex's two guards replicated exactly:
     *  - `^\s*`  : whitespace is skipped with PCRE's own ASCII \s byte
     *    class (space, \t, \n, \r, \v, \f — deliberately NOT \0, which
     *    ltrim would also consume);
     *  - `\b`    : the byte after the verb must not continue an
     *    identifier (SELECTED / DELETES stay prose, "SELECT" at EOS
     *    still matches);
     * and the length guard skips every literal shorter than the shortest
     * verb, which can never match. Only the 8-byte head (longest verb
     * REPLACE + boundary byte) is lower-cased, never the whole literal.
     *
     * @param array<int,?MemberFacts> $facts
     */
    private function isSqlQuery(Cluster $cluster, array $facts): bool
    {
        static $verbs = ['select', 'insert', 'update', 'delete', 'replace'];
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->strings as $value) {
                if (strlen($value) < self::MIN_SQL_LITERAL_LEN) {
                    continue;
                }
                $head = strtolower(substr($value, strspn($value, " \t\n\r\x0B\x0C"), 8));
                foreach ($verbs as $verb) {
                    if (!str_starts_with($head, $verb)) {
                        continue;
                    }
                    $next = substr($head, strlen($verb), 1);
                    if ($next === '' || !self::continuesIdentifier($next)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Can $byte continue an identifier? This is the old regex's trailing
     * \b guard: word bytes are [A-Za-z0-9_] and the head slice is already
     * lower-cased, so A–Z cannot appear. PCRE in its default ASCII mode
     * likewise treats bytes >= 0x80 as non-word, which this test matches
     * exactly.
     */
    private static function continuesIdentifier(string $byte): bool
    {
        return ($byte >= 'a' && $byte <= 'z')
            || ($byte >= '0' && $byte <= '9')
            || $byte === '_';
    }

    /**
     * HTTP call: a verb-shaped MethodCall with args (get/post/put/patch/
     * delete/request/send) or a curl_ / wp_remote_ / file_get_contents
     * function call — AND the URL must be an argument of that same call.
     * A URL string floating anywhere in the body (config defaults
     * carrying example URLs) is not evidence of an HTTP call
     * (output-021).
     *
     * @param array<int,?MemberFacts> $facts
     */
    private function isHttpCall(Cluster $cluster, array $facts): bool
    {
        static $verbs = ['get', 'post', 'put', 'patch', 'delete', 'request', 'send'];
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->methodCalls as $mc) {
                if (!$mc->name instanceof Node\Identifier) {
                    continue;
                }
                if (!in_array(strtolower($mc->name->name), $verbs, true)) {
                    continue;
                }
                if ($mc->args === []) {
                    continue; // verb names without args are not HTTP calls
                }
                if (self::argsCarryUrl($mc->args)) {
                    return true;
                }
            }
            foreach ($f->funcCalls as $fc) {
                if (!$fc->name instanceof Node\Name) {
                    continue;
                }
                $name = strtolower($fc->name->toString());
                if (!(str_starts_with($name, 'curl_')
                    || str_starts_with($name, 'wp_remote_')
                    || $name === 'file_get_contents')) {
                    continue;
                }
                if (self::argsCarryUrl($fc->args)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Does any argument of one HTTP-shaped call carry a URL? Both the
     * MethodCall and FuncCall shapes land here — the two node kinds
     * share the Arg list type (output-042 consolidation).
     *
     * @param array<Node\Arg|Node\ArgPlaceholder|Node\VariadicPlaceholder> $args
     */
    private static function argsCarryUrl(array $args): bool
    {
        foreach ($args as $arg) {
            if ($arg instanceof Node\Arg && self::looksLikeUrl($arg->value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does this expression carry an http(s) URL? Direct string literals
     * and concatenations whose literal part opens the URL count; a bare
     * variable does not (we cannot know its value).
     */
    private static function looksLikeUrl(Node\Expr $e): bool
    {
        if ($e instanceof Node\Scalar\String_) {
            return (bool)preg_match('#^https?://#i', $e->value);
        }
        if ($e instanceof Node\Scalar\InterpolatedString) {
            foreach ($e->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart
                    && preg_match('#^https?://#i', $part->value)) {
                    return true;
                }
            }
            return false;
        }
        if ($e instanceof Node\Expr\BinaryOp\Concat) {
            return self::looksLikeUrl($e->left);
        }
        return false;
    }

    /**
     * Error-handler: try { ... } catch (...) { ... } where the catch
     * body contains a logger call, a rethrow, or any return statement
     * (output-024: the old docblock wrongly demanded an only-return
     * body — the scan accepts the first Return_ it finds among the
     * catch statements, however many returns the body carries).
     *
     * @param array<int,?MemberFacts> $facts
     */
    private function isErrorHandler(Cluster $cluster, array $facts): bool
    {
        // The old /^(log|error|warn|info|debug)$/i whole-name regex is a
        // fixed vocabulary in/out check — in_array over the lower-cased
        // name replicates it exactly on ASCII (output-S18).
        static $logVerbs = ['log', 'error', 'warn', 'info', 'debug'];
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->tries as $tryStmt) {
                foreach ($tryStmt->catches as $catch) {
                    foreach ($catch->stmts as $s) {
                        if ($s instanceof Node\Stmt\Return_) {
                            return true;
                        }
                        if ($s instanceof Node\Stmt\Expression
                            && ($s->expr instanceof Node\Expr\Throw_
                                || ($s->expr instanceof Node\Expr\MethodCall
                                    && $s->expr->name instanceof Node\Identifier
                                    && in_array(strtolower($s->expr->name->name), $logVerbs, true))
                                )
                        ) {
                            return true;
                        }
                    }
                }
            }
        }
        return false;
    }

    /** @param array<int,?MemberFacts> $facts */
    private function isBuilderChain(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->methodCalls as $mc) {
                $depth = 0;
                $cursor = $mc;
                while ($cursor instanceof Node\Expr\MethodCall) {
                    $depth++;
                    $cursor = $cursor->var;
                }
                if ($depth >= 3) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Container registration: cluster lives inside a method named
     * register* / boot* / configureServices* and its (loaded) body
     * actually calls `->bind(...)` / `->set(...)` / `->register(...)`
     * etc.  An unloaded AST gives no evidence — fail closed like the
     * other AST-based detectors (output-021: it used to auto-yes).
     *
     * @param array<int,?MemberFacts> $facts
     */
    private function isContainerRegistration(Cluster $cluster, array $facts): bool
    {
        static $verbs = ['bind', 'set', 'register', 'singleton', 'instance', 'extend', 'autowire'];
        foreach ($cluster->members as $i => $m) {
            $name = strtolower((string)$m->name);
            // The old /^(register|boot|configure)/ prefix-alternation is
            // a fixed vocabulary too — same str_starts_with idiom as
            // isHttpCall (output-S18).
            if (!(str_starts_with($name, 'register')
                || str_starts_with($name, 'boot')
                || str_starts_with($name, 'configure'))) {
                continue;
            }
            $f = $facts[$i];
            if ($f === null) {
                continue; // no evidence, no tag
            }
            foreach ($f->methodCalls as $mc) {
                if ($mc->name instanceof Node\Identifier
                    && in_array(strtolower($mc->name->name), $verbs, true)
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array<int,?MemberFacts> $facts */
    private function isQueryBuilderChain(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->methodCalls as $mc) {
                if ($mc->name instanceof Node\Identifier
                    && in_array($mc->name->name, ['createQueryBuilder', 'getQueryBuilder'], true)
                ) {
                    return true;
                }
            }
            foreach ($f->staticCalls as $sc) {
                if ($sc->name instanceof Node\Identifier
                    && in_array($sc->name->name, ['table', 'query'], true)
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Database-operation tag: cluster contains __DB_READ__, __DB_WRITE__,
     * __DB_UPSERT__ or similar synthetic function calls produced by the
     * DbOpCanonicalizer during --db-aware normalization.
     *
     * @param array<int,?MemberFacts> $facts
     */
    private function isDbOp(Cluster $cluster, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f === null) {
                continue;
            }
            foreach ($f->funcCalls as $call) {
                if ($call->name instanceof Node\Name) {
                    $name = $call->name->toString();
                    if (str_starts_with($name, '__DB_') && str_ends_with($name, '__')) {
                        return true;
                    }
                }
            }
            // Also check for phpdup.dbOp attribute on any node
            if ($f->hasDbOpAttribute) {
                return true;
            }
        }
        return false;
    }

    /**
     * Trivial-accessor tag (engine-057): the member's entire body is a
     * single property read returned verbatim — the DTO getter shape
     * `function getX() { return $this->x; }` (and its closure/arrow
     * twins). Fail-closed like every AST-based detector: an unloaded
     * member AST is no evidence, so it can never carry the tag.
     *
     * @param array<int,?MemberFacts> $facts
     */
    private function isTrivialAccessor(Cluster $cluster, array $facts): bool
    {
        foreach ($cluster->members as $i => $m) {
            if ($m->ast === null || ($facts[$i] ?? null) === null) {
                continue;
            }
            $node = $m->ast;
            $expr = null;
            if ($node instanceof Node\Expr\ArrowFunction) {
                if ($node->expr instanceof Node\Expr\PropertyFetch) {
                    $expr = $node->expr;
                }
            } elseif ($node instanceof Node\Stmt\ClassMethod
                || $node instanceof Node\Stmt\Function_
                || $node instanceof Node\Expr\Closure
            ) {
                // Abstract/interface methods carry a null stmts list.
                $stmts = $node->stmts ?? [];
                if (count($stmts) === 1
                    && $stmts[0] instanceof Node\Stmt\Return_
                    && $stmts[0]->expr instanceof Node\Expr\PropertyFetch
                ) {
                    $expr = $stmts[0]->expr;
                }
            }
            // Require a plain, statically-named property read: $obj->prop.
            // $obj->{$dyn} or $$var->… are not the boilerplate shape.
            if ($expr instanceof Node\Expr\PropertyFetch
                && $expr->var instanceof Node\Expr\Variable
                && $expr->name instanceof Node\Identifier
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The single collecting walk (output-042), memoized per run since
     * output-S13: one pre-order descent of the member AST gathering
     * every node family the AST-based detectors (here and in
     * SolidAnalyzer) query.  Document order matches the NodeFinder
     * traversals this replaced, so every per-bucket scan sees the same
     * sequence it used to — and a memo hit serves the very same
     * MemberFacts a fresh walk would build for this exact object
     * (public signature and returned values unchanged; only the walk
     * count dropped).  Outside any window (no recognizer constructed
     * yet, e.g. library callers) every read computes fresh and
     * attaches nothing, byte-identical to pre-memo behavior.
     */
    public static function collectFacts(Node $memberAst): MemberFacts
    {
        $memo = self::$factsMemo;
        if ($memo === null) {
            return self::computeFacts($memberAst);
        }
        $facts = $memo[$memberAst] ?? null;
        if ($facts !== null) {
            return $facts;
        }
        $facts            = self::computeFacts($memberAst);
        $memo[$memberAst] = $facts;
        return $facts;
    }

    /**
     * The walk itself — the ONLY place gather() runs, and the ONLY
     * place the facts walk counter increments.
     */
    private static function computeFacts(Node $memberAst): MemberFacts
    {
        self::$factsWalkCount++;

        $nodes = [];
        self::gather($memberAst, $nodes);

        $ifs = []; $switches = []; $matches = []; $foreaches = []; $tries = [];
        $methodCalls = []; $funcCalls = []; $staticCalls = []; $strings = [];
        $lowerMethodNames = []; $lowerFuncNames = [];
        $hasConcat = false; $hasDbOpAttribute = false;

        foreach ($nodes as $n) {
            if (!$hasDbOpAttribute && $n->hasAttribute('phpdup.dbOp')) {
                $hasDbOpAttribute = true;
            }
            if ($n instanceof Node\Stmt\If_) {
                $ifs[] = $n;
            }
            elseif ($n instanceof Node\Stmt\Switch_) {
                $switches[] = $n;
            }
            elseif ($n instanceof Node\Expr\Match_) {
                $matches[] = $n;
            }
            elseif ($n instanceof Node\Stmt\Foreach_) {
                $foreaches[] = $n;
            }
            elseif ($n instanceof Node\Stmt\TryCatch) {
                $tries[] = $n;
            }
            elseif ($n instanceof Node\Expr\MethodCall) {
                $methodCalls[] = $n;
                // Rosters mirror the detectors' own filters exactly
                // (Identifier method names, Name function names) so a
                // roster scan and the old node scan agree verdict-for-
                // verdict — output-S18's lowercasing lives HERE, once
                // per AST inside the memoized facts, not per call site.
                if ($n->name instanceof Node\Identifier) {
                    $lowerMethodNames[] = strtolower($n->name->name);
                }
            }
            elseif ($n instanceof Node\Expr\FuncCall) {
                $funcCalls[] = $n;
                if ($n->name instanceof Node\Name) {
                    $lowerFuncNames[] = strtolower($n->name->toString());
                }
            }
            elseif ($n instanceof Node\Expr\StaticCall) {
                $staticCalls[] = $n;
            }
            elseif ($n instanceof Node\Scalar\String_) {
                $strings[] = $n->value;
            }
            elseif ($n instanceof Node\Expr\BinaryOp\Concat) {
                $hasConcat = true;
            }
        }

        return new MemberFacts(
            $ifs, $switches, $matches, $foreaches, $tries,
            $methodCalls, $funcCalls, $staticCalls, $strings,
            $hasConcat, $hasDbOpAttribute,
            $lowerMethodNames, $lowerFuncNames,
        );
    }

    /**
     * Pre-order node enumeration following getSubNodeNames() order —
     * exactly the order PhpParser's NodeTraverser (and therefore
     * NodeFinder) visits nodes in.
     *
     * @param list<Node> $out
     */
    private static function gather(Node $n, array &$out): void
    {
        $out[] = $n;
        foreach ($n->getSubNodeNames() as $name) {
            $sub = $n->{$name};
            if ($sub instanceof Node) { self::gather($sub, $out); continue; }
            if (is_array($sub)) {
                foreach ($sub as $item) {
                    if ($item instanceof Node) {
                        self::gather($item, $out);
                    }
                }
            }
        }
    }
}

/**
 * Facts gathered about ONE member AST by a single collecting walk
 * (output-042) — the shared substrate PatternRecognizer's AST-based
 * detectors and {@see \Phpdup\Architecture\Analyzers\SolidAnalyzer}
 * query instead of each running its own full traversal.
 *
 * Deliberately declared in PatternRecognizer.php: the plan sanctions a
 * "private struct" over a new public file, and the PSR-4 contract is
 * honored because consumers only ever obtain instances through
 * {@see PatternRecognizer::collectFacts()} — which loads this file, and
 * therefore both classes, via the autoloader. A bare `new MemberFacts`
 * from a cold autoloader would not resolve and must not be attempted.
 *
 * Every bucket keeps document order; node lists hold references into
 * the member AST (never copies), so signature recomputation inside the
 * detectors sees exactly what the old findInstanceOf() results saw.
 */
final class MemberFacts
{
    /**
     * @param list<Node\Stmt\If_>        $ifs
     * @param list<Node\Stmt\Switch_>    $switches
     * @param list<Node\Expr\Match_>     $matches
     * @param list<Node\Stmt\Foreach_>   $foreaches
     * @param list<Node\Stmt\TryCatch>   $tries
     * @param list<Node\Expr\MethodCall> $methodCalls
     * @param list<Node\Expr\FuncCall>   $funcCalls
     * @param list<Node\Expr\StaticCall> $staticCalls
     * @param list<string>               $strings  String_ literal values (interpolation parts are
     *                                              Node\InterpolatedStringPart in v5, NOT String_ —
     *                                              same exclusion the old findInstanceOf had)
     * @param list<string>               $lowerMethodNames lower-cased names of every Identifier-named
     *                                              method call, document order — built once per AST in
     *                                              computeFacts so the fixed-vocabulary detectors scan
     *                                              stored bytes instead of re-lowering or regexing per
     *                                              name (output-S18)
     * @param list<string>               $lowerFuncNames   lower-cased full names of every Name-named
     *                                              function call, document order; qualified names keep
     *                                              their separators (\DBAL\prepare → "dbal\prepare")
     */
    public function __construct(
        public readonly array $ifs = [],
        public readonly array $switches = [],
        public readonly array $matches = [],
        public readonly array $foreaches = [],
        public readonly array $tries = [],
        public readonly array $methodCalls = [],
        public readonly array $funcCalls = [],
        public readonly array $staticCalls = [],
        public readonly array $strings = [],
        public readonly bool $hasConcat = false,
        public readonly bool $hasDbOpAttribute = false,
        public readonly array $lowerMethodNames = [],
        public readonly array $lowerFuncNames = [],
    ) {
    }

    /**
     * Lower-cased names of every Identifier-named method call, in
     * document order — the name list SolidAnalyzer's SRP scan consumed
     * from a hand-rolled collect-then-scan traversal before output-042.
     * Since output-S18 this is a plain accessor over the roster the walk
     * already stored: the returned list is value-identical to the old
     * per-call computation (same nodes, same filter, same order), just
     * never recomputed.
     *
     * @return list<string>
     */
    public function methodNames(): array
    {
        return $this->lowerMethodNames;
    }
}
