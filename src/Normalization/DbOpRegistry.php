<?php
declare(strict_types=1);

namespace Phpdup\Normalization;

use PhpParser\Node;

/**
 * Registry of DB-call → canonical-op mappings used by
 * {@see DbOpCanonicalizer} and {@see TrinityCollapser}.
 *
 * The registry classifies every recognised database call into a small
 * set of canonical operations (`db.read`, `db.write`, `db.delete`,
 * `db.execute`, `db.query`) so that semantically equivalent calls
 * across ORMs, query builders, and raw drivers fold to identical
 * tokens during normalisation.
 *
 * **Stock entries** cover the most common PHP database stacks:
 *
 *   - **Eloquent / Laravel**: `Model::find()`, `Model::create()`,
 *     `Model::where()->first()`, `DB::table()`, `DB::select()`.
 *   - **Doctrine ORM**: `EntityManager::find()`, `Repository::find()`,
 *     `EntityManager::flush()`, `EntityManager::persist()`.
 *   - **PDO**: `PDO::query()`, `PDO::prepare()`, `PDOStatement::execute()`,
 *     `PDOStatement::fetch()`, `PDOStatement::fetchAll()`.
 *   - **mysqli**: `mysqli::query()`, `mysqli::prepare()`,
 *     `mysqli_query()`, `mysqli_stmt_execute()`, `mysqli_fetch_assoc()`.
 *   - **PostgreSQL ext**: `pg_query()`, `pg_query_params()`,
 *     `pg_fetch_assoc()`, `pg_fetch_all()`.
 *   - **Generic patterns**: any method literally named `find`,
 *     `findById`, `update`, `delete`, `query`, `execute`
 *     on an unknown receiver — coarse but high-recall.
 *
 * The registry is intentionally biased toward **high recall**: a few
 * benign false positives (e.g. matching a non-DB `query()` method on
 * an unrelated class) are preferable to missing real ORM ↔ raw-SQL
 * clones. Reporters surface the `db-op` cluster tag so reviewers see
 * which clusters were formed via this canonicalisation.
 *
 * **Exception — the generic name tier.** `get`, `all` and `save` are
 * among the most common method names in PHP (cache stores, loggers,
 * collections, form models all define them), so pure-name folding of
 * those three fabricates DB clones of non-DB code. They are excluded
 * from the name-only tier by an **entry flag** on their
 * {@see self::METHOD_OPS} entries — {@see self::ENTRY_FLAG_GENERIC} —
 * with no parallel list to drift out of sync (engine-003 half B,
 * r1 L-7): {@see self::genericNameTier()} and
 * {@see self::requiresReceiverEvidence()} read the same metadata, and
 * both folding engines refuse a call for a tier member unless the
 * receiver (instance chains) or the class name (static calls) carries
 * DB evidence: {@see DbOpCanonicalizer} for `__DB_*__` tokens, and
 * {@see TrinityCollapser::classifyRead()} for trinity reads
 * (engine-005). The evidence oracle itself is the single lifted
 * definition {@see self::hasReceiverEvidence()} /
 * {@see self::classSegmentIsEvidence()} — one implementation, both
 * callers, one vocabulary ({@see self::DEFAULT_RECEIVER_EVIDENCE_NAMES}).
 * A `customMethodOps` entry for a tier
 * name exempts that name **only when the mapping differs from the
 * stock classification** — re-stating `get => db.read` adds no
 * information and must not switch the gate off, because bundled
 * db-aware-* profiles ship exactly such re-statements and are
 * auto-applied by project detection without any user intent.
 *
 * **Customisation**: callers can pass a `customMethodOps` map to the
 * constructor to override or extend the built-in dispatch table.
 * Per-profile overrides land via {@see profiles/db-aware-*.json}
 * (option 4 — symbol-equivalence-class registry). Every custom op
 * value — on both doors — is enum-checked against {@see self::OPS}
 * in the constructor and a non-member throws with the offending
 * entry named and the valid values listed: the registry is public
 * API for library embedders, and an arbitrary op string used to
 * reach the canonicalizer's token minting verbatim (once-210).
 *
 * **Pack hygiene.** Bundled `db-aware-*` packs share method names — a
 * Laravel tree and a bare Illuminate tree issue the very same
 * `->delete()` — so any name shipped by two packs must carry the SAME
 * canonical op in both, and the delete-ish family
 * (`delete`/`truncate` → `db.delete`, `statement` → `db.execute`, and
 * pack-only `affectingStatement` → `db.execute` — agreeing through
 * `statement`'s canonical op, as stock carries no `affectingStatement`
 * entry) must agree with the stock table above. A divergent
 * pack would make the canonical token of an identical call depend on
 * which pack happened to load (once-125: the Laravel pack had drifted
 * `delete` to `db.write` and `statement`/`affectingStatement` to
 * `db.read`, and the ThinkORM pack shipped a duplicated `with` key
 * that `json_decode` silently collapsed). The contract is
 * machine-enforced by {@see \Phpdup\Tests\Unit\Normalization\DbOpRegistryTest}:
 * shared-key agreement across the laravel-family packs, fixture-level
 * token equality under both packs' registries, unique JSON keys in
 * every shipped pack, and the on-disk pack census (29 packs).
 *
 * @internal Used by {@see DbOpCanonicalizer}.
 */
final class DbOpRegistry
{
    public const OP_READ    = 'db.read';
    public const OP_WRITE   = 'db.write';
    public const OP_DELETE  = 'db.delete';
    public const OP_EXECUTE = 'db.execute';
    public const OP_QUERY   = 'db.query';

    /**
     * The canonical op enum — single source for every admission check.
     * {@see \Phpdup\Cli\ConfigLoader::extractDbSymbols()} filters the
     * config/profile/CLI doors against these values; the constructor
     * enforces them at the library-embed door (once-210, PLUG-03) so
     * no op string outside this set can ever reach
     * {@see DbOpCanonicalizer}'s token table.
     *
     * @var list<string>
     */
    public const OPS = [
        self::OP_READ,
        self::OP_WRITE,
        self::OP_DELETE,
        self::OP_EXECUTE,
        self::OP_QUERY,
    ];

    /**
     * Entry flag marking a stock method whose name is too generic for
     * pure-name folding. Tier membership is derived from this flag on
     * the METHOD_OPS entry itself — there is deliberately no parallel
     * list that could drift out of agreement with the dispatch table
     * (engine-003 half B, r1 L-7).
     *
     * An instance call carrying a flagged name is only rewritten into
     * a `__DB_*__` synthetic when the receiver chain supplies DB
     * evidence (builder seed literal or a recognised DB receiver
     * name) — see {@see self::hasReceiverEvidence()}, the single
     * oracle shared by {@see DbOpCanonicalizer} and
     * {@see TrinityCollapser}. Static tier calls consult the same
     * predicate with the class' last segment as the name candidate
     * ({@see self::classSegmentIsEvidence()}). A `customMethodOps`
     * (db_symbols profile) entry
     * exempts the name only when its op differs from the stock
     * classification on the entry below; a verbatim re-statement
     * keeps the gate.
     */
    public const ENTRY_FLAG_GENERIC = 'generic';

    /**
     * Receiver-name evidence for the generic name tier: variable /
     * property names that identify a database-ish object at a glance
     * (`$db`, `$pdo`, `$this->connection`, `$repository`, …). The
     * single vocabulary behind {@see self::hasReceiverEvidence()} and
     * {@see self::classSegmentIsEvidence()} — both folding engines
     * consult the same list (engine-005 lift). Deliberately excludes
     * generic container words like `store`, `cache` or `logger` —
     * those are exactly the non-DB receivers the gate exists to
     * protect (engine-003, engine-005).
     *
     * Stored lower-cased: consumers match with `isset()` on
     * lower-cased names (whole-word).
     *
     * @var list<string>
     */
    public const DEFAULT_RECEIVER_EVIDENCE_NAMES = [
        'db', 'dbc', 'dbh', 'dbal', 'pdo', 'dsn', 'conn', 'connection',
        'link', 'mysqli', 'pgsql', 'postgres', 'sqlite', 'sqlsrv', 'odbc',
        'em', 'entitymanager', 'repository', 'repo', 'dao', 'mapper',
        'query', 'builder', 'querybuilder', 'qb', 'stmt', 'statement',
        'sth', 'cursor', 'resultset', 'doctrine', 'eloquent',
        'model', 'entity', 'record', 'table',
    ];

    /**
     * Memoised lower-cased isset-map of {@see self::DEFAULT_RECEIVER_EVIDENCE_NAMES}
     * for callers without a customised evidence set (TrinityCollapser).
     *
     * @var array<string,true>|null
     */
    private static ?array $defaultEvidenceMap = null;

    /**
     * Stock method names → `[canonical-op, ...entry flags]`
     * (case-insensitive lookup).
     *
     * The first element is always one of the OP_* constants; the rest
     * are metadata flags — currently only
     * {@see self::ENTRY_FLAG_GENERIC}, which puts the name in the
     * receiver-evidence tier ({@see requiresReceiverEvidence()}).
     *
     * @var array<string,non-empty-list<string>>
     */
    private const METHOD_OPS = [
        // Reads
        'find'           => [self::OP_READ],
        'findorfail'     => [self::OP_READ],
        'findbyid'       => [self::OP_READ],
        'findone'        => [self::OP_READ],
        'findoneby'      => [self::OP_READ],
        'findall'        => [self::OP_READ],
        'first'          => [self::OP_READ],
        'firstorfail'    => [self::OP_READ],
        // NOTE: `get`, `all` and `save` carry ENTRY_FLAG_GENERIC — the
        // generic name tier. The canonicalizer refuses to fold them
        // on an instance or static receiver without DB evidence,
        // unless a configuration mapping for the name differs from
        // its stock op below (see {@see requiresReceiverEvidence()}).
        'get'            => [self::OP_READ, self::ENTRY_FLAG_GENERIC],
        'all'            => [self::OP_READ, self::ENTRY_FLAG_GENERIC],
        'fetch'          => [self::OP_READ],
        'fetchall'       => [self::OP_READ],
        'fetchone'       => [self::OP_READ],
        'fetchassoc'     => [self::OP_READ],
        'fetchcolumn'    => [self::OP_READ],
        'fetchrow'       => [self::OP_READ],
        'fetchobject'    => [self::OP_READ],
        'getresult'      => [self::OP_READ],
        'select'         => [self::OP_READ],
        'selectone'      => [self::OP_READ],
        // NOTE: `where`, `whereIn`, `orderBy`, `limit`, `select` (as a
        // builder), `with`, `join` and other intermediate query-builder
        // chain methods are intentionally NOT mapped — they return a
        // Builder, not a result, so the *terminal* call (e.g. ->get(),
        // ->first(), ->update()) is what carries the canonical op.
        // {@see DbOpCanonicalizer::extractTableFromBuilderChain()}
        // walks up the chain from the terminal call to recover the
        // table/entity name from the seed call.

        // Writes
        'save'           => [self::OP_WRITE, self::ENTRY_FLAG_GENERIC],
        'create'         => [self::OP_WRITE],
        'update'         => [self::OP_WRITE],
        'updateorcreate' => [self::OP_WRITE],
        'firstorcreate'  => [self::OP_WRITE],
        'insert'         => [self::OP_WRITE],
        'insertgetid'    => [self::OP_WRITE],
        'persist'        => [self::OP_WRITE],
        'flush'          => [self::OP_WRITE],
        'push'           => [self::OP_WRITE],
        'replace'        => [self::OP_WRITE],
        'upsert'         => [self::OP_WRITE],
        'begintransaction' => [self::OP_WRITE],
        'commit'         => [self::OP_WRITE],
        'rollback'       => [self::OP_WRITE],
        'affectedrows'   => [self::OP_READ],
        'insertid'       => [self::OP_WRITE],
        'count'          => [self::OP_READ],

        // Deletes
        'delete'         => [self::OP_DELETE],
        'destroy'        => [self::OP_DELETE],
        'remove'         => [self::OP_DELETE],
        'forcedelete'    => [self::OP_DELETE],
        'truncate'       => [self::OP_DELETE],

        // Generic execute / query
        'execute'        => [self::OP_EXECUTE],
        'exec'           => [self::OP_EXECUTE],
        'query'          => [self::OP_QUERY],
        'rawquery'       => [self::OP_QUERY],
        'prepare'        => [self::OP_EXECUTE],
        'statement'      => [self::OP_EXECUTE],
    ];

    /**
     * Function names → canonical op (case-insensitive lookup).
     *
     * Procedural drivers (mysqli_*, pg_*, mssql_*, sqlite_*) and the
     * legacy mysql_* extension all map cleanly here.
     *
     * @var array<string,string>
     */
    private const FUNCTION_OPS = [
        // mysqli (procedural)
        'mysqli_query'         => self::OP_QUERY,
        'mysqli_real_query'    => self::OP_QUERY,
        'mysqli_prepare'       => self::OP_EXECUTE,
        'mysqli_stmt_execute'  => self::OP_EXECUTE,
        'mysqli_execute_query' => self::OP_QUERY,
        'mysqli_fetch_assoc'   => self::OP_READ,
        'mysqli_fetch_array'   => self::OP_READ,
        'mysqli_fetch_row'     => self::OP_READ,
        'mysqli_fetch_object'  => self::OP_READ,
        'mysqli_fetch_all'     => self::OP_READ,
        'mysqli_num_rows'      => self::OP_READ,
        'mysqli_insert_id'     => self::OP_WRITE,

        // postgres
        'pg_query'             => self::OP_QUERY,
        'pg_query_params'      => self::OP_QUERY,
        'pg_prepare'           => self::OP_EXECUTE,
        'pg_execute'           => self::OP_EXECUTE,
        'pg_fetch_assoc'       => self::OP_READ,
        'pg_fetch_array'       => self::OP_READ,
        'pg_fetch_row'         => self::OP_READ,
        'pg_fetch_object'      => self::OP_READ,
        'pg_fetch_all'         => self::OP_READ,
        'pg_num_rows'          => self::OP_READ,
        'pg_insert'            => self::OP_WRITE,
        'pg_update'            => self::OP_WRITE,
        'pg_delete'            => self::OP_DELETE,

        // legacy mysql_*
        'mysql_query'          => self::OP_QUERY,
        'mysql_fetch_assoc'    => self::OP_READ,
        'mysql_fetch_array'    => self::OP_READ,
        'mysql_fetch_row'      => self::OP_READ,
        'mysql_fetch_object'   => self::OP_READ,
        'mysql_num_rows'       => self::OP_READ,
        'mysql_insert_id'      => self::OP_WRITE,

        // sqlsrv
        'sqlsrv_query'         => self::OP_QUERY,
        'sqlsrv_prepare'       => self::OP_EXECUTE,
        'sqlsrv_execute'       => self::OP_EXECUTE,
        'sqlsrv_fetch'         => self::OP_READ,
        'sqlsrv_fetch_array'   => self::OP_READ,
        'sqlsrv_fetch_object'  => self::OP_READ,

        // sqlite3
        'sqlite_query'         => self::OP_QUERY,
        'sqlite_fetch_array'   => self::OP_READ,
        'sqlite_fetch_object'  => self::OP_READ,

        // Firebird / InterBase
        'ibase_query'         => self::OP_QUERY,
        'ibase_prepare'       => self::OP_EXECUTE,
        'ibase_execute'       => self::OP_EXECUTE,
        'ibase_fetch_row'     => self::OP_READ,
        'ibase_fetch_assoc'   => self::OP_READ,
        'ibase_fetch_object'  => self::OP_READ,
        'ibase_free_result'   => self::OP_READ,
        'ibase_num_rows'      => self::OP_READ,
        'ibase_insert_id'     => self::OP_WRITE,
        'ibase_affected_rows' => self::OP_READ,
        'ibase_commit'        => self::OP_WRITE,
        'ibase_rollback'      => self::OP_WRITE,
        'ibase_trans'         => self::OP_WRITE,

        // MSSQL / DB-Library (php-dblib or old mssql extension)
        'mssql_query'         => self::OP_QUERY,
        'mssql_fetch_row'     => self::OP_READ,
        'mssql_fetch_array'   => self::OP_READ,
        'mssql_fetch_assoc'   => self::OP_READ,
        'mssql_fetch_object'  => self::OP_READ,
        'mssql_num_rows'      => self::OP_READ,
        'mssql_affected_rows' => self::OP_READ,
        'mssql_free_result'   => self::OP_READ,
        'mssql_close'         => self::OP_READ,
        'mssql_connect'       => self::OP_READ,

        // IBM DB2 / ODBC
        'db2_prepare'         => self::OP_EXECUTE,
        'db2_execute'         => self::OP_EXECUTE,
        'db2_query'           => self::OP_QUERY,
        'db2_fetch_row'       => self::OP_READ,
        'db2_fetch_assoc'     => self::OP_READ,
        'db2_fetch_array'     => self::OP_READ,
        'db2_fetch_object'    => self::OP_READ,
        'db2_num_rows'        => self::OP_READ,
        'db2_affected_rows'   => self::OP_READ,
        'db2_free_result'     => self::OP_READ,
        'db2_get_last_insert_id' => self::OP_WRITE,

        // -------------------- Async MySQL --------------------

        // amphp/mysql
        'amysql_query'          => self::OP_QUERY,
        'amysql_fetch_assoc'   => self::OP_READ,
        'amysql_fetch_row'     => self::OP_READ,
        'amysql_free_result'   => self::OP_READ,

        // reactphp/mysql
        'react_mysql_query'    => self::OP_QUERY,
        'react_mysql_fetch_assoc' => self::OP_READ,
        'react_mysql_fetch_row'   => self::OP_READ,

        // Swoole Coroutine MySQL
        'swoole_mysql_query'   => self::OP_QUERY,
        'swoole_mysql_fetch_assoc' => self::OP_READ,
        'swoole_mysql_fetch_row'   => self::OP_READ,

        // OpenSwoole MySQL (same as Swoole)
        'openswoole_mysql_query' => self::OP_QUERY,

        // Workerman mysql
        'workerman_mysql_query' => self::OP_QUERY,

        // -------------------- Async PostgreSQL --------------------

        // amphp/postgres
        'apg_query'            => self::OP_QUERY,
        'apg_fetch_assoc'     => self::OP_READ,
        'apg_fetch_row'       => self::OP_READ,
        'apg_free_result'     => self::OP_READ,

        // reactphp/postgres
        'react_pg_query'      => self::OP_QUERY,
        'react_pg_fetch_assoc' => self::OP_READ,
        'react_pg_fetch_row'  => self::OP_READ,

        // Swoole coroutine postgres
        'swoole_postgres_query' => self::OP_QUERY,

        // -------------------- Oracle (OCI8) --------------------
        'oci_parse'           => self::OP_EXECUTE,
        'oci_execute'         => self::OP_EXECUTE,
        'oci_fetch'           => self::OP_READ,
        'oci_fetch_assoc'     => self::OP_READ,
        'oci_fetch_row'       => self::OP_READ,
        'oci_fetch_object'    => self::OP_READ,
        'oci_free_statement'  => self::OP_READ,
        'oci_commit'          => self::OP_WRITE,
        'oci_rollback'        => self::OP_WRITE,

        // -------------------- Cassandra (phpcassa) --------------------
        'phpcassa_query'      => self::OP_QUERY,
        'phpcassa_fetch'      => self::OP_READ,

        // -------------------- LevelDB --------------------
        'leveldb_get'         => self::OP_READ,
        'leveldb_put'         => self::OP_WRITE,
        'leveldb_delete'      => self::OP_DELETE,
        'leveldb_open'        => self::OP_READ,

        // -------------------- Memcached --------------------
        'memcached_get'       => self::OP_READ,
        'memcached_set'       => self::OP_WRITE,
        'memcached_add'       => self::OP_WRITE,
        'memcached_replace'   => self::OP_WRITE,
        'memcached_delete'    => self::OP_DELETE,
        'memcached_increment' => self::OP_WRITE,
        'memcached_decrement' => self::OP_WRITE,
        'memcached_flush'     => self::OP_WRITE,
    ];

    /** @var array<string,string> Method-name lookup, lower-cased, op-flattened. */
    private array $methodOps;

    /** @var array<string,string> Function-name lookup, lower-cased. */
    private array $functionOps;

    /** @var array<string,string> Lower-cased method names supplied via customMethodOps → configured op. */
    private array $configuredMethodOps = [];

    /** @var array<string,true> Lower-cased stock method names carrying ENTRY_FLAG_GENERIC, ready for isset(). */
    private readonly array $genericTier;

    /**
     * @param array<string,string> $customMethodOps   Additional or overriding method → op entries.
     *                                                Every value must be one of {@see self::OPS};
     *                                                a foreign op throws at the door (once-210).
     * @param array<string,string> $customFunctionOps Additional or overriding function → op entries.
     *                                                Enum-checked the same way.
     */
    public function __construct(array $customMethodOps = [], array $customFunctionOps = [])
    {
        $methodOps  = [];
        $genericTier = [];
        foreach (self::METHOD_OPS as $name => $entry) {
            $key            = strtolower((string) $name);
            $methodOps[$key] = $entry[0];
            if (in_array(self::ENTRY_FLAG_GENERIC, $entry, true)) {
                $genericTier[$key] = true;
            }
        }
        $this->methodOps  = $methodOps;
        $this->genericTier = $genericTier;

        foreach ($customMethodOps as $name => $op) {
            self::requireCanonicalOp($op, 'method', (string) $name);
            $key = strtolower((string) $name);
            $this->methodOps[$key] = $op;
            $this->configuredMethodOps[$key] = $op;
        }

        $this->functionOps = self::FUNCTION_OPS;
        foreach ($customFunctionOps as $name => $op) {
            self::requireCanonicalOp($op, 'function', (string) $name);
            $this->functionOps[strtolower($name)] = $op;
        }
    }

    /**
     * Admission gate for caller-supplied ops (once-210, PLUG-03). The
     * registry is public API for library embedders — every shipped
     * config door enum-bounds values upstream
     * ({@see \Phpdup\Cli\ConfigLoader::extractDbSymbols()}), but a
     * direct constructor call used to store any string verbatim, and
     * {@see DbOpCanonicalizer} interpolated it into a synthetic node
     * name: an op like `db.cols_x` minted `__DB_COLS_X__`, colliding
     * with the `__DB_COLS_*` payload-signature namespace, with no
     * error. Fail-fast here instead (parse-don't-validate at the
     * boundary): the message names the offending entry and lists the
     * valid values. Same voice as {@see PluginRegistry::fromClassNames()}.
     */
    private static function requireCanonicalOp(mixed $op, string $door, string $name): void
    {
        if (is_string($op) && in_array($op, self::OPS, true)) {
            return;
        }
        $shown = is_string($op) ? "'$op'" : get_debug_type($op);
        throw new \RuntimeException(
            "DbOpRegistry: custom $door op for '$name' is not a canonical op: $shown "
                . '(expected one of: ' . implode(', ', self::OPS) . ')'
        );
    }

    /**
     * Look up the canonical op for a method-call name.
     *
     * @return string|null One of the OP_* constants, or null when the
     *                     method name is not recognised as a DB op.
     */
    public function lookupMethod(string $name): ?string
    {
        return $this->methodOps[strtolower($name)] ?? null;
    }

    /**
     * Whether a method named `$name` may only fold to a `__DB_*__`
     * synthetic when the receiver (instance call) or class name
     * (static call) carries DB evidence.
     *
     * True for every stock name carrying {@see ENTRY_FLAG_GENERIC} on
     * its METHOD_OPS entry ({@see genericNameTier()} — derived, no
     * parallel list) except when a `customMethodOps` mapping for that
     * name carries information the stock table lacks: an op
     * **different** from the stock classification (the user asserting,
     * e.g., that their `get()` is a write). A verbatim re-statement of
     * the stock op adds nothing and keeps the gate — decisive because
     * bundled db-aware-* packs re-state these very names verbatim
     * (18 of the 29 packs map tier names; every bundled mapping is a
     * re-statement) and auto-applied profiles must never be able to
     * silently switch the gate off. Case-insensitive on the name;
     * op values are compared verbatim (the `db.*` enum).
     */
    public function requiresReceiverEvidence(string $name): bool
    {
        $key = strtolower($name);
        if (!isset($this->genericTier[$key])) {
            return false;
        }
        $configured = $this->configuredMethodOps[$key] ?? null;
        if ($configured === null) {
            return true;
        }
        // Every genericTier member is by definition a stock entry, so
        // the METHOD_OPS lookup below is guaranteed present past the
        // tier guard (custom entries never carry the flag).
        return $configured === self::METHOD_OPS[$key][0];
    }

    /**
     * The generic name tier — stock method names flagged
     * {@see ENTRY_FLAG_GENERIC} on their METHOD_OPS entry, lower-cased
     * and sorted. Derived from the dispatch table itself, so it can
     * never drift out of agreement with it (engine-003 half B, r1 L-7).
     *
     * @internal No production consumer yet (test and docblock readers
     *           only); wave-5 wiring candidate — doctor/TUI listing or
     *           docs generator (engine-S06b r1 N-2).
     * @return list<string>
     */
    public function genericNameTier(): array
    {
        $names = array_keys($this->genericTier);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * The default receiver-evidence set as a lower-cased `isset()`
     * map — the vocabulary {@see self::hasReceiverEvidence()} and
     * {@see self::classSegmentIsEvidence()} consume when a caller has
     * no customised set (the {@see DbOpCanonicalizer} seam is the only
     * extender today). Memoised; derived from
     * {@see self::DEFAULT_RECEIVER_EVIDENCE_NAMES}, the one list.
     *
     * @return array<string,true>
     */
    public static function defaultReceiverEvidenceNames(): array
    {
        if (self::$defaultEvidenceMap === null) {
            self::$defaultEvidenceMap = array_fill_keys(
                array_map('strtolower', self::DEFAULT_RECEIVER_EVIDENCE_NAMES),
                true,
            );
        }
        return self::$defaultEvidenceMap;
    }

    /**
     * Evidence oracle for the generic name tier, instance calls (see
     * the {@see self::ENTRY_FLAG_GENERIC} doctrine). Lifted verbatim
     * from {@see DbOpCanonicalizer} so {@see TrinityCollapser} shares
     * the single definition — engine-005, "no parallel list to drift".
     *
     * Three strict arms; each carries actual DB signal. Deliberately
     * NOT the table-extraction helper: any static-rooted chain yields
     * a non-null "entity" there (the class-name fallback is right for
     * labelling, wrong for evidence), which let
     * `Cache::tags('x')->get($k)` re-fold to the bug's fabricated
     * EXACT hash (engine-003 F-3).
     *
     *   1. **Seed literal** — a `table()` / `from()` / `into()` call
     *      with a string-literal argument anywhere in the receiver
     *      chain (`DB::table('users')->…->get()`, `$x->table('users')->get()`).
     *   2. **Receiver name** — a variable or property hop along the
     *      chain (`$db`, `$this->connection`, `$repository`) whose
     *      name is in `$evidenceNames` — whole-word.
     *   3. **Evidence class seed** — the chain bottoms out at a
     *      static call whose class' last segment is itself an
     *      evidence name (`Model::where(…)->get()`). Domain models
     *      whose class name has not been admitted via the evidence
     *      seam (`User::where(…)->get()`) stay unfolded, which is the
     *      lossless direction until the config wiring leg feeds them.
     *
     * Stops at anything that is not a plain property/method/array hop
     * (function-call results, expressions); no hop, no evidence.
     *
     * @param array<string,true> $evidenceNames Lower-cased receiver-name
     *                                          evidence set (built from
     *                                          {@see self::DEFAULT_RECEIVER_EVIDENCE_NAMES}
     *                                          plus any seam extras).
     */
    public static function hasReceiverEvidence(Node\Expr $node, array $evidenceNames): bool
    {
        $cursor = $node;
        for ($i = 0; $i < 10; $i++) {
            $var = $cursor->var ?? null;
            if ($var === null) {
                return false;
            }
            if ($var instanceof Node\Expr\Variable && is_string($var->name)) {
                return isset($evidenceNames[strtolower($var->name)]);
            }
            if ($var instanceof Node\Expr\PropertyFetch || $var instanceof Node\Expr\NullsafePropertyFetch) {
                if (
                    $var->name instanceof Node\Identifier
                    && isset($evidenceNames[strtolower($var->name->name)])
                ) {
                    return true;
                }
                $cursor = $var;
                continue;
            }
            if ($var instanceof Node\Expr\MethodCall || $var instanceof Node\Expr\NullsafeMethodCall) {
                if (self::seedLiteralIn($var) !== null) {
                    return true;
                }
                $cursor = $var;
                continue;
            }
            if ($var instanceof Node\Expr\ArrayDimFetch) {
                $cursor = $var;
                continue;
            }
            if ($var instanceof Node\Expr\StaticCall) {
                return self::seedLiteralIn($var) !== null
                    || self::classSegmentIsEvidence($var->class, $evidenceNames);
            }
            return false;
        }
        return false;
    }

    /**
     * Whether a static-call class is an evidence-bearing name by its
     * last segment (`App\Models\Repository` → `repository`). Dynamic
     * class expressions carry no name signal and are refused. The
     * static-call face of the same oracle consumed by
     * {@see self::hasReceiverEvidence()}.
     *
     * @param array<string,true> $evidenceNames
     */
    public static function classSegmentIsEvidence(Node\Name|Node\Expr $class, array $evidenceNames): bool
    {
        if (!$class instanceof Node\Name) {
            return false;
        }
        $parts = explode('\\', $class->toString());
        $last = strtolower((string)end($parts));
        return isset($evidenceNames[$last]);
    }

    /**
     * The table name when $call is a builder seed — `table('users')` /
     * `from('users')` / `into('users')` with a string-literal first
     * argument — otherwise null. Used as the strict structural
     * evidence arm and mirroring the seed verbs
     * {@see DbOpCanonicalizer::extractTableFromBuilderChain()} extracts.
     */
    private static function seedLiteralIn(
        Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $call
    ): ?string {
        if (!$call->name instanceof Node\Identifier) {
            return null;
        }
        if (!in_array(strtolower($call->name->name), ['table', 'from', 'into'], true)) {
            return null;
        }
        $arg0 = $call->args[0] ?? null;
        if ($arg0 instanceof Node\Arg && $arg0->value instanceof Node\Scalar\String_) {
            return $arg0->value->value;
        }
        return null;
    }

    /**
     * Look up the canonical op for a function-call name.
     *
     * @return string|null One of the OP_* constants, or null when the
     *                     function name is not recognised as a DB op.
     */
    public function lookupFunction(string $name): ?string
    {
        return $this->functionOps[strtolower($name)] ?? null;
    }

    /**
     * Build a default registry containing the stock entries shipped
     * with phpdup. Equivalent to `new DbOpRegistry()`.
     */
    public static function default(): self
    {
        return new self();
    }
}
