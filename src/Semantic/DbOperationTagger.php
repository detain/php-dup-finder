<?php
declare(strict_types=1);

namespace Phpdup\Semantic;

use PhpParser\Node;
use Phpdup\Normalization\DbOpRegistry;

/**
 * Walks an AST and produces a `tag → count` multiset of recognised
 * database operations.
 *
 * The summary is a coarse, dialect-agnostic shape: a function that
 * does one DB read and one DB write looks the same as another
 * function with one read and one write, regardless of whether the
 * libraries are Eloquent, Doctrine, PDO, mysqli, raw SQL, or any
 * mix.
 *
 * Status (once-S32 truth pass, engine-S31 catalog policy): LIVE
 * through the ML sidecar only — {@see \Phpdup\Ml\PairFeatures}
 * builds DB-tag pair features with this tagger (default constructor
 * injection). The type-4 tag-Jaccard scoring band of option 3 of
 * the retired ORM/DB-semantic-dedup plan (fd74e30) rides
 * {@see \Phpdup\Similarity\BehaviouralSimilarity}, which is a
 * PLANNED tier NOT WIRED into the Clusterer (engine-S31a ledger
 * row 3; docs/adr/0003 erratum 2026-11-21) — so no clustering
 * output consults these tags today.
 *
 * **Example summary**
 *
 *   ['db.read' => 2, 'db.write' => 1, 'db.execute' => 1]
 *
 * means the block performs two reads, one write, and one execute
 * (e.g. a `prepare`+`execute` pair) — the *shape* a similarity
 * scorer can compare against another summary.
 *
 * **Recognition**
 *
 * Reuses the same {@see DbOpRegistry} as
 * {@see \Phpdup\Normalization\DbOpCanonicalizer}, so the recognised
 * call set is identical: Eloquent, Doctrine, query builders, PDO,
 * mysqli (object + procedural), `pg_*`, `sqlsrv_*`, `sqlite_*`,
 * legacy `mysql_*`, plus the generic CRUD verbs.
 *
 * Synthetic `__DB_<OP>__` calls produced by an earlier
 * canonicalisation pass also contribute to the summary — they
 * carry the canonical op as a `phpdup.dbOp` attribute set by
 * {@see \Phpdup\Normalization\DbOpCanonicalizer::ATTR_OP}, which
 * the tagger picks up directly so the tag stream stays consistent
 * regardless of whether the input AST is original or canonicalised.
 * The name-based fallback (attribute absent) is closed against
 * {@see DbOpRegistry::OPS}: only the five canonical op tokens tag,
 * never a `__DB_COLS_<set>` payload name whose member set happens
 * to end in `__` (engine-S18 / engine-020).
 */
final class DbOperationTagger
{
    public function __construct(
        private readonly DbOpRegistry $registry = new DbOpRegistry(),
    ) {
    }

    /**
     * Tag every recognised DB call in $node and return a
     * `tag → count` multiset.
     *
     * Stops at function boundaries within the block: nested closures
     * are walked for tags too because they typically capture and
     * mutate the same database state. Callers wanting a strict
     * single-frame summary should run the tagger on the block's
     * direct stmts instead of the whole node.
     *
     * @return array<string,int>
     */
    public function tag(Node $node): array
    {
        $tags = [];

        // engine-S32: one streaming pass replaces the old find()
        // materialization. The call-class admission guard is kept
        // verbatim: lookup() reads the phpdup.dbOp attribute BEFORE any
        // instanceof narrowing, so only call nodes may ever reach it —
        // exactly the set the old find() filter admitted.
        NodeWalker::walk($node, function (Node $call) use (&$tags): void {
            if (!$call instanceof Node\Expr\MethodCall
                && !$call instanceof Node\Expr\NullsafeMethodCall
                && !$call instanceof Node\Expr\StaticCall
                && !$call instanceof Node\Expr\FuncCall
            ) {
                return;
            }
            $op = $this->lookup($call);
            if ($op !== null) {
                $tags[$op] = ($tags[$op] ?? 0) + 1;
            }
        });
        return $tags;
    }

    /**
     * Resolve a single call node to its canonical op tag, or null
     * if unrecognised.
     *
     * Order of resolution:
     *   1. `phpdup.dbOp` attribute (set by DbOpCanonicalizer when
     *      the call has already been canonicalised).
     *   2. Synthetic `__DB_<OP>__(…)` function names (parsed by the
     *      visible suffix when the attribute is missing — e.g. when
     *      the AST was deserialized without preserving attributes).
     *      The parsed segment must be one of the five
     *      {@see DbOpRegistry::OPS} to tag at all: names in the
     *      `__DB_` payload-signature namespace that merely end in
     *      `__` (engine-020) are structural tokens, not ops, and
     *      contribute no tag.
     *   3. Registry lookup against the original method/function name.
     *
     * Accepts Node (not Node\Expr) because the {@see NodeWalker}
     * iteration hands over the broader Node base and the call-classes
     * are admitted by the method's own filter. The first branch's
     * instanceof guards re-narrow before any access.
     */
    private function lookup(Node $call): ?string
    {
        $attr = $call->getAttribute('phpdup.dbOp');
        if (is_string($attr) && $attr !== '') {
            return $attr;
        }
        if ($call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name) {
            $name = $call->name->toString();
            if (str_starts_with($name, '__DB_') && str_ends_with($name, '__')) {
                // engine-S18 (engine-020): the shape match alone is
                // not sufficient. The payload-signature name
                // `__DB_COLS_<set>` rides the same `__DB_` namespace,
                // and a member set ending in `__` (an adversarial
                // column literally named `user__` joins as
                // `foo_user__`) terminates the minted name in `__`
                // too — the old unconditional suffix parse minted a
                // bogus `db.cols_…` op tag which rode straight into
                // the PairFeatures multiset (`tags` arm,
                // src/Ml/PairFeatures.php) and onto the ML sidecar
                // wire. The fallback is now closed against the
                // registry's op set: only the five `__DB_<OP>__`
                // tokens DbOpCanonicalizer::SYNTH_TOKENS can produce
                // are ops; anything else in the `__DB_` name space is
                // a structural payload token and contributes nothing.
                $op = 'db.' . strtolower(substr($name, 5, -2));
                return in_array($op, DbOpRegistry::OPS, true) ? $op : null;
            }
            return $this->registry->lookupFunction($name);
        }
        if ($call instanceof Node\Expr\StaticCall && $call->name instanceof Node\Identifier) {
            return $this->registry->lookupMethod($call->name->name);
        }
        if (($call instanceof Node\Expr\MethodCall
            || $call instanceof Node\Expr\NullsafeMethodCall)
            && $call->name instanceof Node\Identifier
        ) {
            return $this->registry->lookupMethod($call->name->name);
        }
        return null;
    }
}
