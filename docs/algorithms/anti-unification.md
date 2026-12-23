# Anti-unification algorithm

Given a set of similar blocks (a cluster), find the common abstraction:
a generalized AST plus a set of typed holes where the members differ.
This is the stage that turns "these five methods are the same except
the field names" into a parameterised function.

## Inputs

- `Cluster::$members` — the Block objects (their `canonical` ASTs, loaded
  via `BlockAstLoader` under `lazy_ast`, or already held in memory).
- Config knobs: `optionalBlocksEnabled`, `optionalBlocksMaxPerCluster`,
  and `optionalBlocksMinSegmentLength` — the last one is **admitted,
  validated and threaded into `AntiUnifier`'s constructor but never
  read** (DA-06; php-dup-finder-once-078): the LCS promotes every
  unmatched template statement regardless of run length. It rides the
  cluster cache key even so, so changing it invalidates warm caches
  while producing identical clusters — an open implement-vs-document
  owner ruling, written here so the doc matches the code today.
- Not a knob but a code constant: `AntiUnifier::MAX_UNIFY_MEMBERS`
  (= 32, `src/Refactor/AntiUnifier.php`). A cluster fatter than the cap
  is routed through a deterministic representative set — see
  "Member cap: routed clusters" below.
- The seed template — the member chosen as the universalisation base.

## Output

- `Cluster::$generalizedAst` — a deep clone of the winning template
  (minted in `AntiUnifier::unify()`). It keeps the SEED's content at hole positions
  — a placeholder is a hole ID whose position lives in `holePaths`,
  not text stamped into the AST (the old "every hole position is
  replaced by its placeholder" phrasing was wrong — once-068).
- `Cluster::$holes` — `list<Hole>`; each hole carries:
  - `id` / `placeholder` — three generated families share one id
    space; the prefix separates the namespace for consumers, and the
    wire census of all three is documented in
    `docs/JETBRAINS_PLUGIN.md` (the `holes[]` table):
    - `__P<n>` — value holes, every kind except `optional_block`
      (minted by `AntiUnifier::createHole()`);
    - `__O<n>` — `optional_block` holes
      (minted by `AntiUnifier::createOrAppendOptionalHole()`);
    - `__cap` — the routed-cluster sentinel (`AntiUnifier::CAP_SENTINEL`):
      a fixed literal, never counter-minted, at most one per cluster and
      only when a routed cluster's walk found zero divergences (the
      sentinel arm of `AntiUnifier::unify()`) — see "Member cap".
    `__P` and `__O` draw on one shared
    `UnifyContext::$holeCounter`, so the numbers interleave across the two
    families and never restart per family. The placeholder is the
    hole's ID and key into `holePaths` — it is NOT stamped as text
    into the generalized AST, which keeps the seed's CONTENT at hole
    positions (`walk()` only ever reads the template). The
    `$`-carrying token is a render-time projection: `CodeParam` puts
    `suggestedName` first and falls back to the sanitized placeholder
    (`CodeParam::namePart()` via `CodeParam::sanitizeId()`), so `$__P3`-style
    names reach a
    signature or an extracted body (`ApplyExtractor::replaceHolesWithParams()`
    sets `Variable(bareName(...))` at the hole path) only when synthesis
    proposed nothing usable; `__cap` renders no parameter line at all
    (`SignatureBuilder::buildSignature()` skips it; the shared
    `SignatureBuilder::renderedHoleVars()` filters it). (once-019, once-068)
  - `kind` — one of `literal`, `identifier`, `name`, `subtree`,
    `optional_block` (emission rules below). `kindForLeaf` maps scalar
    nodes (strings, ints, floats, interpolated strings) → `literal`,
    `Expr\Variable` → `identifier`, `Node\Identifier` / `Node\Name`
    → `name` (including `VarLikeIdentifier`, a subclass), everything
    else at a leaf position → `subtree`. A historical `call` kind
    was documented but never minted (its dead consumer branches are
    a separate cleanup) — do not write matching on it.
  - `observedValues` — one entry per member, in `Cluster::$members`
    order (the walk visits seed-first order, so rows are reordered
    after unification). A row is either a repr string or the
    canonical gap marker `Hole::MISSING` (the empty string
    — NOT a printable fake; reporters project `null`/`absent` from the
    data, never a magic token found in it);
  - `repr` grammar (what an observed row looks like): strings go
    through `var_export` (single-quoted with escapes), ints print
    bare, floats `var_export` too (float typing survives:
    `1.0`, not `1`); variables render `$name`, identifiers bare,
    names FQN-ish via `toString()`; expression/stmt subtrees are
    pretty-printed; unprintable shapes fall back to `<NodeType>`.
  - `degraded` — set when the hole's row set is incomplete evidence:
    a member simply had no node at the path (a shorter block), a row
    that was never gathered, an optional alignment with
    member-side extras — see step 3 — or ANY hole of a routed cluster
    (see "Member cap: routed clusters"). The flag is a hole-wide
    HEDGE — "some MISSING rows may be never-observed", never WHICH
    rows; the per-row truth lives in the item-4.1 sidecar named under
    "The difference carriers (item 4.1)".
- `Cluster::$holePaths` — `hole id → AST path`, produced by the walk
  and consumed by `ApplyExtractor` (the member call-site rewrite in
  `--apply`). Paths are template-relative and survive the row remap.

## Steps

1. **Seed choice (multi-seed).** For clusters with ≥ 3 members, trial
   the 3 largest as templates (`SEED_CANDIDATES = 3`; ties keep scan
   order under the stable sort) and keep the one whose walk yields the
   smallest hole set. The winner's context is carried forward — there
   is no production re-walk; the post-walk passes are the pad and the
   row remap (and one deep clone of the template AST). Below 3 members
   the walk runs once against the picked seed index. Worst case is 3
   trial walks (the 2026-04 "worst case is 3×" promised less than the
   then-shipped code did and more than today's does; the dated
   erratum in `docs/adr/0002-anti-unification.md` carries the
   provenance).

2. **Lockstep walk** of seed and each other member over the AST. At
   each node:
   - both sides null → continue;
   - either side null, or the kinds differ → `subtree` hole;
   - both scalar leaves → compare; equal → continue; different → leaf
     hole kinded by `kindForLeaf` (`literal` / `identifier` / `name`,
     falling back to `subtree`);
   - node arrays: matched subnode keys recurse normally; statement
     arrays of unequal length take the LCS path (step 3) when
     `optionalBlocksEnabled` and both sides actually look like
     statement lists; otherwise (and whenever that pipeline refuses —
     see the two caps in step 3) the whole array becomes one `subtree`
     hole;
   - holes are created with their earlier members accounted: a
     predecessor the walk proved token-equal at this path gets the
     seed's repr as its row; one that diverged at or above the path
     (or never reached it) gets `Hole::MISSING` with the hole degraded
     (output-018: silence is never recorded as agreement).

3. **Optional-segment LCS.** For two statement arrays of different
   length (`{a;b;c;d}` vs `{a;b;c}`), hash every statement and run a
   longest-common-subsequence DP over the hash sequences. Matched
   positions recurse; unmatched TEMPLATE positions become
   `optional_block` holes (the seed has a statement there, the member
   does not). The observed row for a member that lacks the segment is
   `Hole::MISSING` — a **verified absence when the hole stands
   undegraded** (the walk saw the slot and it held nothing;
   appendObserved, T4d): `degraded:false` + MISSING says "this member
   definitely lacks it", `degraded:true` says some MISSING rows may be
   never-observed gaps — the two cases share the row; since item 4.1
   the difference is carried PER ROW by the descriptors sidecar: a
   witnessed absence keeps its `absent` descriptor and passes
   `Hole::isVerifiedAbsent()` even on a degraded hole, while a
   never-observed pad row has a null descriptor and stays ambiguous
   (once-069 — the pre-4.1 wording here, "the flag carries the
   difference", overstated what is only a hole-wide hedge). The row
   for a member that HAS the segment is its repr.

   Two caps guard the abstraction:

   - `optional_blocks.max_per_cluster` (default 3) bounds how many
     optional holes a cluster can carry. When the alignment would push
     the count past the cap, the ENTIRE divergent array collapses into
     one `subtree` hole instead of shipping more optional `bool`
     parameters than the `max_per_cluster` cap admits
     (the alignment rework).
   - `optional_blocks.min_segment_length` is documented and threaded
     but NOT enforced (see Inputs) — once wired it will suppress
     promoting gaps shorter than N statements.

   Member-side extras (statements this member has that the template
   lacks) cannot become holes — holes are template-relative — so when
   they exist, every optional segment born from that alignment is
   marked `degraded`, flagging that the synthesized booleans understate
   what the member drops.

4. **Backfill (pad).** `fillGaps` runs after the winning walk and pads
   every hole's row array to the full member count: holes born while
   earlier subnodes diverged are never reached by later members, and
   the pad records those rows explicitly as `Hole::MISSING` with the
   hole degraded (output-018). The old whole-hole backfill with the
   seed's repr is retired — silence is no longer recorded as agreement.

5. **Remap.** Rows emerge from the walk in internal (seed-first) slot
   order. `remapRowsByMemberId` addresses every row by the cluster
   MEMBER ID that owns it and re-emits all rows into `Cluster::$members`
   order in one pass over all holes (php-dup-finder-once-039)
   — order-correct whatever the walk permutation is, and duplicate
   members (content-derived ids) pair by occurrence order. The output
   shape is unchanged: a dense positional list in member order —
   positional is the contract reporters and ApplyExtractor's member
   walk index by; only the establishment of that order moved from a
   positional assumption to id addressing. Id-less fixtures (hand-built
   clusters without the ids PreprocessStage stamps) fall back to the
   local 0↔seedIdx transposition (output-018's unconditional,
   placeholder-aware form), and a belt loop inside refuses to ever
   skip the remap on a mis-ordered call.

6. **Downstream.** `ParameterSynthesizer` walks `observedValues`
   (skipping MISSING rows — they are absence, not observation) to infer
   each hole's type and suggested name; the boolean params for
   `optional_block` holes are synthesized with the same
   observed-values-only law. `Cluster::$holePaths` is consumed by
   `ApplyExtractor`, which lands member call-site rewrites as a
   write-window transaction with read-back verification:
   the abstraction keeps each member's declaration and only its body
   delegates, so a refused target rolls the window back
   instead of leaving half-rewritten files. The optional-segments
   pattern tag and the `bool $include* = false` parameter story that
   flow from steps 3-6 are what turns "block 1 has 5 stmts, block 2
   has 3 of those" into `function f(..., bool $includeFooBar = false)`.

## Member cap: routed clusters

`AntiUnifier::MAX_UNIFY_MEMBERS` = 32 (`src/Refactor/AntiUnifier.php`)
is a code constant, not a config knob. A cluster with more members
than that is ROUTED (the gate in `AntiUnifier::unify()`): the walk runs over a
deterministic representative set and the remaining members become a
COUNTED TAIL. `AntiUnifier::representativeCount()` is the shared law for the
walk, RefactorStage's honest tail narration, and its `--stats`
surface — a cluster is routed exactly when it is smaller than the
member count. The motivation is measured, not theoretical: the class
docblock records 10.4 s at N=1600 growing ~3× per doubling, and
routing bounds the worst storm cluster to `AntiUnifier::SEED_CANDIDATES`
× `MAX_UNIFY_MEMBERS` member walks.

Representative selection is content-stable (disclosed law,
`AntiUnifier::pickRepresentatives()`): rank by AST size descending, then member id ascending (ids are content-derived, so equal ids mean equal
content), then cluster position ascending; keep the top 32 and walk
them in CLUSTER order. Largest-first mirrors what the seed search
optimises — a deep template keeps the abstraction tight — so step 1
operates over the walked list, not the raw member list.

The row contract does not loosen: every hole still carries one row per
CLUSTER member, dense and positional. Walked slots land at their
members' cluster positions under the same 0↔seedIdx swap law
(`AntiUnifier::remapRowsToClusterPositions()`); every tail slot becomes a
`Hole::MISSING` row with a NULL descriptor (same leg) — never-observed,
never a witness — and EVERY hole of a routed cluster is
`Hole::markDegraded()`, regardless of how complete its
representative rows look.

A routed cluster whose walk finds zero divergences still owes the
truth about its tail, so one synthetic sentinel hole is minted
(the sentinel arm of `AntiUnifier::unify()`): placeholder `__cap`
(`AntiUnifier::CAP_SENTINEL`), kind `subtree`,
path = template root (`holePaths` entry `[]`), every row MISSING,
every descriptor null, degraded. That is what keeps the consumer chain
honest: routed ⇒ some hole degraded ⇒
`HoleCoverage::isDegraded()` ⇒
`RefactorPatchReporter` refuses `--apply`
(`RefactorPatchReporter::evidenceRefusal()`) — even for the
all-identical giant cluster, because an unverified tail must never be mechanically
rewritten. `SignatureBuilder` skips the sentinel from the parameter
render (`SignatureBuilder::buildSignature()`), so `$__cap` never
fabricates an argument.

**Kind, not degree.** A routed cluster's holes differ in kind, not in
degree, from a walked cluster's. They are not "the same abstraction
with a few rows left blank": a MISSING row there is never-observed,
never a verified absence (tail descriptors are null — ambiguous by
construction); a hole set computed over 32 selected members is a claim
about a sub-population chosen by a selection law, not evidence about
the rest; and "zero divergences among representatives" READS as exact
agreement, which is precisely why the sentinel exists — without a hole
to degrade, the refusal chain above would have nothing to see.
Downstream must read degraded + routed as "this generalization was
never verified against the full member list".

## The difference carriers (item 4.1)

The `degraded` flag is a hole-wide hedge; the per-row truth lives in a
sidecar on `Hole.php`. It is the in-process and cluster-cache payload
(the wire shape of a hole stays the eight keys of
`docs/JETBRAINS_PLUGIN.md`'s `holes[]` table — the sidecar is not a
report field):

- `$descriptors` (`src/Refactor/Hole.php`) — one entry per row,
  positionally aligned with `$observedValues` and riding the SAME address law
  through both remaps (`AntiUnifier::remapRowsToClusterPositions()` and
  `AntiUnifier::remapRowsByMemberId()`): a moved row moves its witness.
  Each entry is the observed node's
  descriptor (`type` / `callNames` / `containsExit` / `scalar`,
  `ObservationDescriptor::build`), the witnessed-absence marker
  (`ObservationDescriptor::absent()`, type
  `ObservationDescriptor::ABSENT_TYPE`), or null (never-gathered pad,
  routed tail, pre-4.1 legacy row).
- `templateDescriptor` (`src/Refactor/Hole.php`) — the TEMPLATE-side witness,
  captured at hole birth wherever the template node is in hand
  (birth legs in `AntiUnifier::createOrAppendOptionalHole()` for `__O`
  and `AntiUnifier::createHole()` for `__P`; null for
  whole-array collapses and for the `__cap` sentinel). It lets the
  drift analyzer name "the guard the cluster's template holds" on
  cache-warm runs where the generalizedAst is stripped (the cluster
  cache nulls it on store — `ClusterCache::save()`;
  `DriftAnalyzer::guardDrift()` reads the descriptor).
- `Hole::isVerifiedAbsent($memberIndex)` — the strong
  reading of a MISSING row: the row is MISSING **and** its descriptor
  type is `absent`. Unlike the degraded flag, it licenses a per-member
  absence claim even on a degraded hole (`DriftAnalyzer::classifyPresenceRows()` consumes
  it); MISSING-without-marker stays ambiguous, and no consumer may
  claim against it.

Row grammar, in one breath: a repr row is an observation; MISSING +
`absent` descriptor is a WITNESSED absence; MISSING + null descriptor
is an ambiguity the hole-wide `degraded` hedge exists to say out loud.

## Complexity

- Per-pair: O(n) where n is the seed's AST size — one walk.
- Multi-seed: 3 × per-pair worst case (trial walks; the winner is
  reused, and pad + remap are each a single O(holes × members) pass).
- Routed cluster (m > 32): still at most SEED_CANDIDATES ×
  MAX_UNIFY_MEMBERS member walks regardless of m (see "Member cap") —
  the tail costs positional row placement, not AST walking.
- LCS per statement-array: O(n × m) on the two array lengths, once per
  (seed, member) pair that has a length mismatch.
- The optional-hole COUNT is bounded by `max_per_cluster` (step 3's
  cap), which limits the hole-set size, not the DP cost.

In practice the entire `unify()` pass is microseconds-per-cluster on
typical projects.

## Member-AST release seam

`RefactorStage` stops being the place member ASTs are parked for the rest
of the run: once the four enrichment passes (anti-unification, synthesis,
signature, tagging) have consumed a cluster's member trees, the seam
`RefactorStage::releaseMemberAsts()` — the ONE named home, called by both
the serial loop and the fork-parent merge loop, law documented there —
detaches `$block->ast` from every NON-FINAL member. The final member is
the cluster's surviving representative per `HoleCoverage::canonicalTemplate()`
(medoid, else first): the very Block JsonReporter, DiffReporter and
EvidencePackBuilder name as the template anchor keeps its tree.

The release is not a deletion: each detached block rides a run-scoped
release ledger (window opened per `iter()`, the same discipline as the
RefactorStage facts memo). `ReportStage` re-serves exactly the ledger blocks
that are members of the clusters it reports — a controlled `BlockAstLoader`
re-load mirroring the fork-lazy provenance rule, `trustFreshScan()` on
fresh-scan runs — so the architectural analyzers (`SolidAnalyzer` reads
`$m->ast`) see the same attached set as before the seam existed; after
them the release is handed back. Members released-and-never-re-served stay
detached, and the report tail consumes them through lanes that already
treat an unloaded member as a first-class input on today's fork-lazy path
(`RefactorPatchReporter`'s located-node fallback, `ApplyExtractor`'s
self-hydration).

Two exemptions, both load-bearing laws: the synthetic fold kinds the
pipeline may never unload (`script` / `window` / `fragment` / `text` —
never release what can never reload, mirroring `ClusterStage::unloadAsts`;
`html_script` is NOT exempt, its derive arm is a live re-derivation path),
and members whose AST is already null (a lazy fork parent never attached
them — the ledger records only what was detached, so the re-load restores
exactly the set that was there). The reload carries the plugin-containment
and relocation-degrade notes onto the run's degrade-note carrier with
iter()'s dedup law.

## Dated notes (2026-11-22 doc-truth wave)

- `BinaryOp\Greater_` — the class name used in the worked-path example
  of this document family (it lived in the deep-dive's §example) is
  wrong on every php-parser major: `Expr\BinaryOp\Greater` (the
  trailing underscore marks a handful of reserved-word classes;
  `Stmt\Throw_` had one, gone in v5). The deep-dive itself lives
  outside this file; its correction is a sibling lane's (a review report
  row — this document carries the finding's memory so the name never
  re-grows here).
- The kind vocabulary above (`literal|identifier|name|subtree|
  optional_block`) supersedes the earlier text's `literal/name/call/
  subtree/optional_block`: `call` never emitted, `identifier` did
  (DA-09), and `Hole.php`'s own docblock still lists `call` while
  omitting `optional_block` (the class is outside this document's scope;
  report row).
- The `min_segment_length` inertness is the one knob whose story here
  will change: whichever way the owner ruling lands (implement the
  filter in the LCS, or retire the knob), this Inputs bullet and step
  3's second cap update together.

## Dated notes (2026-12-04 docs-truth wave)

- once-019 / once-068 / once-069: the placeholder grammar now
  enumerates all three generated families (`__P<n>` / `__O<n>` /
  `__cap`), the member cap and the routed-cluster sentinel are
  documented here for the first time, and "the flag carries the
  difference" is retired in favour of the item-4.1 per-row carriers
  (`$descriptors` / `templateDescriptor` / `isVerifiedAbsent`). The
  old Output text claimed the placeholder is "rendered as `$__P<n>` in
  the template body": false on disk — the generalized AST keeps seed
  content at hole positions and `CodeParam` projects the placeholder
  into names only as a render-time fallback.
  `docs/JETBRAINS_PLUGIN.md` already carried the complete wire grammar
  (its `holes[]` table); this file was the stale surface.
- The step note now said out loud in the cap section: a >32-member
  cluster's holes differ in kind, not degree.
