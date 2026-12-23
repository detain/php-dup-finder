# Anti-unification deep dive

How phpdup turns a cluster of similar code blocks into a single
suggested abstraction with parameter holes.

## The problem

Given two methods:

```php
function notifyHigh($user, $score) {
    if ($score > 10) {
        send('admin', $user);
    }
}

function notifyMid($user, $score) {
    if ($score > 20) {
        send('moderator', $user);
    }
}
```

we want to recover the abstraction:

```php
function notifyByThreshold($user, $score, int $threshold, string $value): mixed
{
    if ($score > $threshold) {
        send($value, $user);
    }
}
```

— **automatically**, with type-inferred parameter names, and in
`SignatureBuilder`'s documented parameter order: the members' shared
formals lead (`ParamIntersection` promotes the positional prefix every
member already declares), the synthesized holes follow in unification
order, and any defaulted `optional_block` knobs land last — PHP keeps
defaulted parameters at the end of the list.

## Algorithm

`Phpdup\Refactor\AntiUnifier` runs in three phases:

### 1. Seed selection

Pick a member to use as the **template**. The seed should be the
most-general member — the one that has the most structure other
members can specialise from.

phpdup tries the top `SEED_CANDIDATES` (currently 3) candidates
ranked by AST size and keeps the seed that produces the fewest holes
(multi-seed search; see `pickBestSeed()`). Falls back to size-only
when there are ≤ 2 candidates.

### 2. Path-based unification

Walk the seed and every other member in lockstep. Record divergences
as `Hole` objects keyed by AST path — segments are template sub-node
names and list indices (`NodePath` grammar; the side-table key joins
them with `/`):

```
__P0 → ["stmts", 0, "cond", "right"]                          → 10 / 20
__P1 → ["stmts", 0, "stmts", 0, "expr", "args", 0, "value"]  → 'admin' / 'moderator'
```

The template AST itself is untouched — divergences live in the
`UnifyContext::$holes` side table.

Naming guard (once-020 — planted so the phantom never re-grows on this
side of the family): where prose needs the node the hole sits in, it is
`PhpParser\Node\Expr\BinaryOp\Greater` — no trailing underscore, which
marks only php-parser's reserved-word classes (`Stmt\If_` is real;
`BinaryOp\Greater_` exists in no major). Class segments can never
appear in `holePaths` rows anyway — the sub-node-name + int-index
grammar above is exhaustive (`NodePath::toPathList()` contract) — and
the family-wide memory of the adjudication lives in the dated notes of
`docs/algorithms/anti-unification.md`.

### 3. Optional-segment LCS

When subtrees are arrays of statements with **different lengths**,
run LCS over per-statement structural hashes. Matched positions
recurse normally; unmatched template positions become
`optional_block` holes — emitted as `bool $includeFooBar = false`
parameters in the suggested signature.

This is the magic that lets

```php
function long()  { a(); b(); c(); d(); e(); }
function short() { a(); b(); c(); }
```

cluster together with

```php
function commonShape(bool $includeD = false, bool $includeE = false) {
    a(); b(); c();
    if ($includeD) { d(); }
    if ($includeE) { e(); }
}
```

without forcing a brittle whole-array hole on the difference.

The `commonShape` block is an illustrative target shape, not emitted
output. Hand the `long`/`short` pair as written to the refactor stage
(`AntiUnifier` → `ParameterSynthesizer` → `SignatureBuilder`) as shipped
and the signature reads
`function long(bool $includeOptionalBlock = false, bool $includeOptionalBlock1 = false): mixed`
— the knob-name mint (`camelCaseFromSegment`) reaches for the first
identifier of ≥3 characters in the absent segment, so the one-letter
verbs `d()` / `e()` fall through to the role tail, and the second hole
takes a collision digit. Their paths surface as `__O0 → ["stmts", 3]`
and `__O1 → ["stmts", 4]`: optional segments key `__O`, synthesized
parameters key `__P`, both off one counter per run.

## Hole post-processing

After unification, two more passes refine the holes:

- **`ParameterSynthesizer`** classifies each hole's observed values
  (int / float / string / bool / null / class-string) and emits a
  union type when types disagree. Generates a friendly parameter
  name from the longest common substring of the observed values, or
  falls back to a role name (`$threshold`, `$value`, `$callback`).
- **`PatternRecognizer`** tags clusters with high-level shape
  labels (`strategy`, `state-machine`, `sql-builder`, `crud-handler`,
  `controller-action`, etc.) so reviewers can prioritise familiar
  patterns first.

## Confidence vs safety

The pipeline emits two scores per cluster:

- **`confidence`** — how sure the unifier is the members
  structurally agree. Anchored to the cluster's pairwise
  similarity, with subtree-hole and namespace-spread penalties.
- **`safety`** — how mechanical-refactor-friendly the cluster
  looks. Combines hole-type quality, member count (a scoring rule
  in the code, `SafetyScorer::memberCountFactor()` — pair penalty,
  3–8 bands best, plateau above; not a benchmark measurement), and
  pattern-tag deltas. Reviewers should sort by safety, not just
  impact.

## Worked example

Feed the two notify functions above to `bin/phpdup analyze`. On a
toy corpus the run widens the net (`--min-block-size 4 --max-df 0.5
--min-impact 1`; the defaults tune for real codebases and would skip
this pair). The `function`-kind cluster below is reported as
captured — its location table and a second, nested-`if` cluster
(same divergence, impact 3) elided at the `⋮` mark. The transcript
is a sample run of exactly this toy pair on a HEAD build, quoted
verbatim — re-run the two functions with those knobs to reproduce
it; treat it as an illustration of the pipeline's output, not a
benchmark claim:

```
── Cluster #1   similarity 1.00   impact 5   members 2   EXACT ─────────────────
⋮
── Suggested abstraction ───────────────────────────────────────────────────────
┌───────────────────────────────────────────────────────────────────────────────────┐
│  function notifyByThreshold($user, $score, int $threshold, string $value): mixed  │
└───────────────────────────────────────────────────────────────────────────────────┘

── Holes ───────────────────────────────────────────────────────────────────────
╭────────────┬────────┬─────────┬──────────────────────╮
│ PARAM      │ TYPE   │ KIND    │ OBSERVED             │
├────────────┼────────┼─────────┼──────────────────────┤
│ $threshold │ int    │ literal │ 10, 20               │
│ $value     │ string │ literal │ 'admin', 'moderator' │
╰────────────┴────────┴─────────┴──────────────────────╯

  placement: data_table — Every hole is a literal (4 distinct observed values) — the pair differs by data, not control flow; a lookup table plus one driver function replaces the cluster.

  patterns: config-driven
  ✓ confidence 1.00 · safety 1.00
```

— exactly the abstraction we wanted: the `$user`/`$score` formals
lead the list because both members declare that positional prefix
(`ParamIntersection::promote`), the typed holes follow in
unification order, and confidence 1.00 · safety 1.00 is this pair's
measured verdict at the shipped scoring rules.
