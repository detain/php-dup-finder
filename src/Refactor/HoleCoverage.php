<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;
use Phpdup\Util\NodePath;
use PhpParser\Node;

/**
 * How much of a cluster's generalized template is hole.
 *
 * Item 5.4 replaces the plan's old ">40% holes → drop" heuristic with an
 * honest measurement plus a knob: {@see \Phpdup\Cli\Config::$maxHoleCoverage}
 * names the coverage fraction at which a cluster is still worth a full
 * signature, and beyond it reporters mark the cluster `re_expressed` with
 * the longest hole-free statement run as its `hole_fragment`. Nothing is
 * ever dropped — the evidence is surfaced degraded, never silently deleted.
 *
 * Coverage counts AST units (nodes, plus non-node array slots, plus scalar
 * leaves at observed positions) inside hole subtrees over all units of the
 * template. Hole paths come from {@see Cluster::$holePaths}, which are
 * template-relative, so this needs no AST reload beyond what the cluster
 * already carries (null AST → null coverage, e.g. residue-only clusters).
 *
 * The threshold semantics defined here — coverage above the ceiling reads
 * "mostly holes", degraded rows read "untrustworthy evidence" — are
 * consumed on BOTH sides of the pipeline: the report surfaces mark such a
 * cluster `re_expressed` (CliReporter, JsonReporter) and the F1b apply
 * branch refuses to hoist it mechanically
 * ({@see \Phpdup\Reporting\RefactorPatchReporter}, php-dup-finder-output-020):
 * one measurement, one knob, evidence that is annotated in reports and
 * refused at apply — never silently trusted.
 *
 * output-S17 (php-dup-finder-output-026) lifts JsonReporter's lazy
 * coverage guard (output-S41's provable-zero leg) into this class as
 * {@see self::coverageLazy()} — the shared read for every per-cluster
 * report consumer — and gives it a run-scoped memo, opened in lockstep
 * with {@see \Phpdup\Reporting\ClusterScope::beginRun()}, so a hole-less
 * template never walks the AST and each cluster's tally is computed at
 * most once per run across every reporter instantiation. The raw
 * {@see self::coverage()} walker stays public and un-memoized: it is the
 * measurement itself; coverageLazy is the posture around it.
 */
final class HoleCoverage
{
    /**
     * Fraction (0..1) of the template's AST units covered by hole subtrees,
     * or null when the cluster carries no generalized AST.
     */
    public static function coverage(Cluster $cluster): ?float
    {
        $template = $cluster->generalizedAst;
        if (!$template instanceof Node) {
            return null;
        }
        $holes    = self::holeKeys($cluster);
        [$total, $covered] = self::tally($template, NodePath::root(), $holes);
        return $total > 0 ? $covered / $total : 0.0;
    }

    /**
     * Run-scoped coverage memo of the open window, keyed by cluster
     * IDENTITY (SplObjectStorage keeps its keys alive, so two clusters
     * can never alias a slot while both exist). Null outside every
     * window: pure compute path, attach nothing. Same determinism law
     * as {@see \Phpdup\Reporting\ClusterScope}'s spread memo — and the
     * two memos share one lifecycle: ClusterScope::beginRun() resets
     * both, so no reporter can serve a previous run's coverage across a
     * cluster-cache replay / Watch / Server re-entry.
     *
     * @var \SplObjectStorage<Cluster, float|null>|null
     */
    private static ?\SplObjectStorage $coverageMemo = null;

    /** Actual coverage() dispatches since the window opened (since
     *  process start when no window has ever been opened). */
    private static int $coverageTallyCount = 0;

    /**
     * output-S17: open a fresh coverage-memo window — swap in empty
     * storage and zero the tally counter. Called by
     * {@see \Phpdup\Reporting\ClusterScope::beginRun()} alongside the
     * spread-memo reset (ReportStage::run() opens exactly one window
     * per run). Calling it again invalidates ALL memoized coverage —
     * the next read recomputes from the cluster as it is NOW.
     */
    public static function beginRun(): void
    {
        self::$coverageMemo       = new \SplObjectStorage();
        self::$coverageTallyCount = 0;
    }

    /**
     * Honest observability counter: coverage() tallies actually
     * dispatched since the current window opened (reset by beginRun();
     * since process start when none). Incremented ONLY inside
     * compute(), so the provable-zero arm and memo hits can never
     * inflate it — and a vacuous always-zero read is impossible while
     * the HoleCoverageTest pins stay green. Mirrors
     * {@see \Phpdup\Reporting\ClusterScope::memberWalks()}.
     */
    public static function coverageTallies(): int
    {
        return self::$coverageTallyCount;
    }

    /**
     * The shared lazy/memo coverage read for report surfaces —
     * output-S17 (php-dup-finder-output-026) lifts JsonReporter's
     * output-S41 guard into this class so CliReporter and the F1b
     * apply gate stop paying the AST walk they can never need, and
     * every reporter instantiation in a run shares the tally it must
     * pay. The answer is by construction the SAME value
     * {@see self::coverage()} gives — behaviour-identical, cost-cut:
     *
     *  - provable-zero: a template carrying NO hole paths can only
     *    ever tally [total ≥ 1, covered = 0] (a Node root counts
     *    itself), so the answer is the float 0.0 WITHOUT the walk
     *    (0/N === 0.0 exactly, IEEE) and no tally is dispatched;
     *  - run memo: inside an open window each cluster's tally
     *    computes AT MOST ONCE; later reads serve the stored answer.
     *    Null-template clusters delegate (the callee's own guard
     *    answers null) and the null rides the memo too.
     *
     * Hole-list re-walks (fragmentSpan, isDegraded) stay OUTSIDE this
     * leg — cheap scans were never the finding; the AST tally is.
     */
    public static function coverageLazy(Cluster $cluster): ?float
    {
        if ($cluster->generalizedAst instanceof Node && $cluster->holePaths === []) {
            return 0.0;
        }
        $memo = self::$coverageMemo;
        if ($memo === null) {
            return self::compute($cluster);
        }
        // 2026-12-14 (CI-repair lane): offsetExists(), not contains() —
        // SplObjectStorage::contains() is deprecated since PHP 8.5 and the
        // two spellings are documented-identical (the 8.5 matrix leg's
        // failOnDeprecation made this src-attributed call fatal there).
        if ($memo->offsetExists($cluster)) {
            return $memo[$cluster];
        }
        $coverage       = self::compute($cluster);
        $memo[$cluster] = $coverage;
        return $coverage;
    }

    /**
     * The one dispatch seam: counts the tally, walks the template.
     * The ONLY site the counter increments (S15-vacuity discipline —
     * every skip stays visible as a missing increment).
     */
    private static function compute(Cluster $cluster): ?float
    {
        self::$coverageTallyCount++;
        return self::coverage($cluster);
    }

    /**
     * Top-level statements of the template body (whenever the root node
     * carries a `stmts` list). Read via get_object_vars so the dynamic
     * php-parser property stays honest to static analysis.
     *
     * @return list<mixed>
     */
    public static function rootStmts(Cluster $cluster): array
    {
        $template = $cluster->generalizedAst;
        if (!$template instanceof Node) {
            return [];
        }
        $stmts = get_object_vars($template)['stmts'] ?? null;
        return is_array($stmts) ? array_values($stmts) : [];
    }

    /**
     * Longest hole-free run among the template's top-level body statements.
     *
     * @return null|array{start:int,length:int} null when the template root
     *         has no `stmts` body list, or every top-level statement is
     *         touched by a hole.
     */
    public static function fragmentSpan(Cluster $cluster): ?array
    {
        if (!$cluster->generalizedAst instanceof Node) {
            return null;
        }
        $stmts = self::rootStmts($cluster);
        if ($stmts === []) {
            return null;
        }
        $holes  = self::holeKeys($cluster);
        $start  = 0;
        $length = 0;
        $run    = 0;
        $best   = 0;
        foreach (array_keys($stmts) as $idx) {
            $coveredHere = false;
            $prefix      = 'stmts/' . $idx;
            foreach ($holes as $key => $_) {
                if ($key === $prefix || str_starts_with((string)$key, $prefix . '/')) {
                    $coveredHere = true;
                    break;
                }
            }
            if ($coveredHere || isset($holes[''])) {
                $run = 0;
                $start = (int)$idx + 1;
            } else {
                $run++;
                if ($run > $length) {
                    $length = $run;
                    $best   = $start;
                }
            }
        }
        return $length > 0 ? ['start' => $best, 'length' => $length] : null;
    }

    /**
     * @return array<string, true> hole-path keys ("stmts/2/expr/var/name" style)
     */
    public static function holeKeys(Cluster $cluster): array
    {
        $keys = [];
        foreach ($cluster->holePaths as $path) {
            $keys[NodePath::keyOfList($path)] = true;
        }
        return $keys;
    }

    /**
     * The cluster's canonical template member (item 5.4a): the medoid the
     * greedy-ball split centered on when one was recorded, else the
     * historical members[0]. This is the cluster's REPRESENTATIVE — not
     * necessarily the exact AST root AntiUnifier generalized from (its
     * pickBestSeed optimizes hole count and may land on a different
     * member); seed identity is intentionally not persisted (no Cluster
     * field). Every template consumer — diff anchor, JSON evidence keys —
     * resolves through here so the report surfaces cannot disagree about
     * what stands for the cluster.
     */
    public static function canonicalTemplate(Cluster $cluster): ?Block
    {
        $members = $cluster->members;
        if ($members === []) {
            return null;
        }
        if ($cluster->medoidId !== null) {
            foreach ($members as $m) {
                if ($m->id === $cluster->medoidId) {
                    return $m;
                }
            }
        }
        return $members[0];
    }

    /**
     * output-S26 (php-dup-finder-output-018): does any hole in this
     * cluster carry degraded evidence — a row that is a structural gap
     * or an unverifiable presence claim, rather than an observation?
     *
     * Apply-side consumers gate on this before trusting a hole's value
     * set (the S45 apply-args / S51 refusal chain): with the pad
     * invariant (every hole has one row per member) the desync lies can
     * no longer hide as SHORT lists — they surface here as flagged
     * placeholder rows.
     */
    public static function isDegraded(Cluster $cluster): bool
    {
        foreach ($cluster->holes as $hole) {
            if ($hole->isDegraded()) {
                return true;
            }
        }
        return false;
    }

    /**
     * The cluster's degraded holes, in cluster hole order.
     *
     * @return list<Hole>
     */
    public static function degradedHoles(Cluster $cluster): array
    {
        $out = [];
        foreach ($cluster->holes as $hole) {
            if ($hole->isDegraded()) {
                $out[] = $hole;
            }
        }
        return $out;
    }

    /**
     * @param NodePath            $path
     * @param array<string, true> $holes
     * @return array{int,int} [total units, units inside holes]
     */
    private static function tally(mixed $value, NodePath $path, array $holes): array
    {
        $key = $path->key();
        if (isset($holes[$key])) {
            $units = self::units($value);
            return [$units, $units];
        }
        if ($value instanceof Node) {
            $total   = 1;
            $covered = 0;
            foreach ($value->getSubNodeNames() as $sub) {
                [$t, $c]      = self::tally($value->$sub, $path->child($sub), $holes);
                $total       += $t;
                $covered     += $c;
            }
            return [$total, $covered];
        }
        if (is_array($value)) {
            $total   = 0;
            $covered = 0;
            foreach ($value as $idx => $item) {
                [$t, $c]  = self::tally($item, $path->child($idx), $holes);
                $total   += $t;
                $covered += $c;
            }
            return [$total, $covered];
        }
        if ($value === null) {
            return [0, 0];
        }
        return [1, 0];
    }

    /** Count of AST units at an arbitrary slot (node subtree, list, scalar). */
    private static function units(mixed $value): int
    {
        if ($value instanceof Node) {
            $total = 1;
            foreach ($value->getSubNodeNames() as $sub) {
                $total += self::units($value->$sub);
            }
            return $total;
        }
        if (is_array($value)) {
            $total = 0;
            foreach ($value as $item) {
                $total += self::units($item);
            }
            return $total;
        }
        return $value === null ? 0 : 1;
    }
}
