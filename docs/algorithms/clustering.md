# Clustering algorithm

The clustering stage groups similar blocks into `Cluster` objects.

## Inputs

- Index: `BlockIndex` mapping block IDs → (structuralHash, ngramBag).
- Thresholds: `similarityThreshold` (0.80 by default), `treeThreshold` (0.85),
  containment `optional_blocks.containment` (0.85) with size-ratio floor
  `optional_blocks.min_overlap` (0.6), `ir_threshold` (0.85), the behavioural
  floor (`Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD`, 0.85 — an internal
  constant with no CLI flag and no config key; the scorer value alone arms
  it) and `ml_pair_threshold` (0.80) for the three optional rescuers.
- Candidate budget: `candidateBudget` (default 60,000,000; 0 = unlimited).

## Flow

```
Blocks (structuralHash, ngramBag)
   |
   +-- identical hashes --? --yes--> Phase 1 exact buckets --> emit exact clusters (see coverage rule)
   |
   +-- no --> generate candidate pairs (inverted n-gram index,
              boilerplate n-grams above max_df skipped,
              F3 mass-bound pre-filter [default on], budget applied,
              --symbols forced pairs prepended [default off],
              --lsh-tier MinHash/Bloom pairs appended behind the base
                merge [default off],
              fragment-suppression exclusions [only when fragments minted])
              |
              PairScoreWorker (forked or in-process) / serial engine:
              |
              +-- Jaccard >= 0.80? --no--> containment lens (optional_blocks):
              |                             Containment >= 0.85 AND
              |                             size ratio >= 0.60? --yes--> edge, tier 'containment'
              |                              --no--> IR arm (scorer=ir)? --yes--> edge, tier 'ir'
              |                                       --no--> behavioural arm (scorer=behavioural)?
              |                                                --yes--> edge, tier 'behavioural'
              |                                                 --no--> ML arm (ml_pair_url)? --yes--> edge, tier 'ml'
              |                                                          --no--> REJECT
              |
              +-- yes, but larger member over max_ted_size? --> edge, tier 'jaccard-unverified'
              |
              +-- yes, under cap: APTED (behind the size-delta + shapelet-sketch
                  pre-filters; BOTH engines charge the aggregate APTED
                  budget per paid verdict — once-S39)
                   |
                   +-- ted >= 0.85? --yes--> edge, tier 'jaccard', weight min(jac, ted)
                   |                       (first-wins: the tier records the lens
                   |                        that FOUND the match — there is no
                   |                        'ted' tier)
                   +-- no (refuted): serial engine drops the pair to the IR,
                       behavioural and ML arms (containment stays closed); the
                       fork engine rejects it outright (twin gap, report-only —
                       see Parallelism).
   (all edges above:)
   Union-Find on edges -> components
   Greedy medoid-ball split (DEFAULT ON) -> Clusters
```

Equivalently as a dot graph:

```dot
digraph clustering {
  rankdir=TB;
  blocks [shape=box, label="Blocks (hash, bag)"];
  buckets [shape=diamond, label="Same\nstructuralHash?"];
  cands  [shape=box, label="Candidate pairs\n(inverted index, max_df, budget)"];
  jac    [shape=diamond, label="Jaccard\n>= threshold?"];
  cap    [shape=diamond, label="Larger member\nover max_ted_size?"];
  ted    [shape=diamond, label="APTED\n>= threshold?"];
  cont   [shape=diamond, label="Containment >= 0.85\nAND ratio >= 0.60?"];
  ir     [shape=diamond, label="IR bag Jaccard\n>= ir_threshold?"];
  beh    [shape=diamond, label="Behavioural overlap\n(--scorer=behavioural)\n>= 0.85 floor?"];
  ml     [shape=diamond, label="ML score\n>= ml_pair_threshold?"];
  uf     [shape=box, label="Union-Find"];
  split  [shape=box, label="Medoid-ball split\n(default ON)"];
  out    [shape=box, label="Clusters"];

  blocks -> buckets;
  buckets -> cands [label="no"];
  cands -> jac;
  jac -> cap [label="yes"];
  cap -> out [label="yes: jaccard-unverified edge", style=dashed];
  cap -> ted [label="no"];
  ted -> out [label="yes: jaccard edge min(jac,ted)", style=dashed];
  jac -> cont [label="no"];
  cont -> out [label="yes: containment edge", style=dashed];
  cont -> ir [label="no"];
  ir -> out [label="yes: ir edge", style=dashed];
  ir -> beh [label="no"];
  beh -> out [label="yes: behavioural edge", style=dashed];
  beh -> ml [label="no"];
  ml -> out [label="yes: ml edge", style=dashed];
  out -> uf;
  uf -> split;
  split -> out;
}
```

(The dashed edges are the tier-minting accepts, not stage outputs; the
`out -> uf -> split -> out` cycle reads "clusters assembled from the
edge set, then split". Same meaning as the numbered flow above.)

Steps:

(1) **Exact-hash clusters (Phase 1).** Blocks sharing a `structuralHash`
    are already duplicates; every bucket of ≥ 2 members becomes an
    `exact = true` cluster with similarity 1.0. Pair evidence: each exact
    cluster MINTS its own full C(n,2) all-pairs ladder
    (`Clusterer::mintExactPairs()`) — rows with the same shape the scoring
    lane emits (`blockA`, `blockB`, `matchTier: 'exact-hash'`,
    `matchScore: 1.0`), endpoints in canonical strcmp-ascending id order,
    so machine consumers join adjacency for the highest-confidence class
    exactly as they do for type-2/3. (The old contract — exact clusters
    carry an EMPTY `pairs` list because `buildExactPairs()` was a stub —
    died with output-S30, owner ruling 2026-12-03; the structural hash is
    still the evidence, but the ladder rides `Cluster::$pairs`.)
    The mint is budget-charged like the near lane's yield stream (eng-01,
    engine-001/once-015): `cluster()` computes each bucket's ladder size
    arithmetically (overflow-safe: halving before the multiply) and bills
    it against `candidateBudget` BEFORE a single row is allocated — the
    bucket whose mint would carry the run past pair number budget+1 halts
    with `CandidateBudgetException` (its census counts the multi-member
    bucket members the phase-1 sweep considered, the halting bucket
    included). Below the cap the mint stays pair-for-pair identical: the
    guard never reorders, truncates, or skips a bucket that fits. Both
    `--exact-only` and the full path emit the ladder; membership legs are
    untouched by the mint (only `$cluster->pairs` rides).

    **Coverage rule at emission (engine-054).** A phase-1
    exact bucket is suppressed only when some emitted `exact=true`
    cluster already carries the WHOLE bucket. Otherwise — members that
    rode into a weaker near-dup cluster, or got split across medoid
    balls, or were never emitted at all — the bucket keeps its own
    exact headline alongside those clusters. Overlapping membership is
    therefore by design; triadic-closure tightening of ball membership
    is a documented non-goal.

(2) **Candidate pairs.** For non-exact pairs, use an inverted index on
    n-gram identity — two blocks sharing any n-gram are candidates. This
    replaces O(n²) pair enumeration with O(total n-grams) index building.
    Skips "boilerplate" n-grams appearing in more than `max_df`
    (max document frequency, 0.01 default) of blocks. The candidate
    stream is capped at `candidateBudget` pairs; overflow throws
    `CandidateBudgetException` (rendered as a `phpdup:` error line, exit
    1). Each proposed pair first pays the F3 mass-bound pre-filter
    (default on) below — pairs the bound proves cannot reach any tier's
    threshold never enter scoring; when the filter is armed the budget
    counts the SURVIVING stream.

    Three lanes flank that natural enumeration: the `--symbols`
    forced-symbol lane PREPENDS name-bonded pairs ahead of it, the
    `--lsh-tier` MinHash/Bloom lane APPENDS approximated pairs behind the
    base merge, and the fragment-suppression rules EXCLUDE
    structurally-bonded pairs from inside it (once-075 — all three
    documented in their own sections below the F3 filter). With the flags
    disarmed and the default kinds roster minting no `fragment` blocks,
    none of the lanes touches the stream and this step is the whole
    story.

(3) **Jaccard similarity.** For candidate pairs, compute
    `|A ∩ B| / |A ∪ B|` over multiset n-gram fingerprints (bag sizes
    from each block's `ngram_size` n-grams). Below `similarityThreshold`
    → the pair continues to the containment/IR/behavioural/ML ladder in
    step (4). Above threshold → the pair pays the tree cost gate: if the LARGER
    member exceeds `max_ted_size` (default 800 = the extraction ceiling,
    so the gate is inert unless explicitly lowered), the pair is accepted
    on the bag verdict alone, stamped `jaccard-unverified`; otherwise
    APTED runs on the two ASTs. APTED costs are computed once per pair;
    the result is `ted_sim`. The confirmed edge mints tier `jaccard`
    weighted `min(jac, ted_sim)` (first-wins tier policy — see
    `docs/adr/0003-similarity-stack.md`).

    A TED REFUTATION no longer ends the pair's story on the serial
    engine: refuted pairs fall through to the IR, behavioural and ML arms
    (steps (5)-(7)) — but never to containment (refutation keeps a
    structural veto over bag restatement). The forked pair worker still
    rejects refuted pairs at the gate (see the Parallelism note).

(4) **Containment tier (type-3).** When `optional_blocks.enabled` (on
    by default) and the Jaccard gate REJECTED the pair (not merely
    TED-refuted — see step 3), compute containment score (below) and
    size ratio: containment >= 0.85 AND size ratio >= 0.60 → mark as
    a near-duplicate pair, tier `containment`, edge similarity = the
    containment score; AntiUnifier handles the optional-block alignment
    per step 3 of `docs/algorithms/anti-unification.md`. This tier catches
    subset clones like `{ a(); b(); }` vs `{ a(); b(); c(); }` that
    Jaccard penalises for size mismatch.

(5) **IR tier.** With `--scorer=ir` (default off), pairs still unclaimed
    after the Jaccard/containment gates are re-scored with an IR token-bag
    Jaccard; passes at or above `ir_threshold` emit `ir` tier edges.

(6) **Behavioural tier.** With `--scorer=behavioural` (default off — and
    the scorer value is the ONLY arming door: the acceptance floor,
    `Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD` = 0.85, is an internal
    constant with no CLI flag and no config key), pairs still unclaimed
    after the IR arm are judged by behavioural overlap over the CANONICAL
    ASTs — `BehaviouralSimilarity` scores dataflow summaries (var-name /
    call-multiset / return-shape / side-effect / DB-op-tag bands) plus,
    with the `ControlFlowGraph` config injected, CFG shape closeness: the
    type-4 dimension the token bags cannot see. A pass at or above the
    floor emits a `behavioural` tier edge weighted by the score (same
    tier semantics as the IR arm). The arm is mirrored byte-for-byte in
    BOTH scoring engines (serial `Clusterer::scorePairsSerially()` and
    the forked `PairScoreWorker::score()`); a block whose canonical was
    never normalized carries no behavioural evidence and the arm skips it
    (the IR lift-failure precedent).

(7) **ML pair tier.** With `--ml-pair-url`, still-unclaimed pairs are
    scored by the external model; a pass at or above `ml_pair_threshold`
    emits an `ml` tier edge. Unreachable → null → pair dropped.

(8) **Union-Find** merges every edge-connected component into a cluster.
    Near-subset and IR/behavioural/ML-tier edges join components exactly
    like Jaccard edges.

(9) **Medoid-ball split** (default ON) — see the next section.

(10) **Similarity computation** per cluster.

## Medoid-ball split

**Default: on.** `Clusterer::DEFAULT_SPLIT_CLUSTERS = true` (with
`DEFAULT_MIN_SPLIT_SIZE = 2`). The default-off posture this document used
to describe is history — retired by improve-logic plan item 1.4 (ruling
§5b, the commit that replaced single-linkage with the greedy medoid-ball
split; the bare "1.4" era-tag elsewhere in this repo names that plan
item, not a schema or package version); today every shipped run that
does not construct `Clusterer` programmatically with `splitClusters:
false` gets the split. To opt out programmatically, pass
`splitClusters: false` when constructing `Clusterer` (no CLI flag).

After Union-Find, each component is one big cluster — which over-merges
through long "daisy chains" of near-threshold matches (a≈b≈c≈d with every
edge barely passing, but a vs d clearly different). Greedy medoid-ball
splitting tightens that:

- **Medoid** = the member with the most still-remaining neighbours — a
  neighbour *count* (degree), never a sum of edge similarities.
  `Clusterer::pickMedoid()` (`src/Clustering/Clusterer.php`)
  ranks remaining-degree descending, then `structuralHash` ascending with
  first-wins on equal hash (scan order), so the partition never depends on
  edge arrival order. engine-052 pre-maintains the degrees as incremental
  counters inside `splitComponent()`, making each round O(k) instead of an
  O(k²) rescan over every member's adjacency list.
- **Ball** = the medoid plus every still-remaining member adjacent to it
  in the materialised edge list (`Clusterer::splitComponent()`). Every such
  edge already passed its composite tier's floor when it was scored, so
  "no member below its medoid threshold" holds by construction — there is
  no separate threshold re-check. The ball stands as its own cluster once
  it holds at least `minSplitSize` members (`Clusterer::splitComponent()`).
- **Similarity** per sub-cluster = the group's weakest member-vs-medoid
  *anchor edge*: a running `min` over `$group['anchors']`, where an
  attached residue straggler contributes its group-link tether instead
  (`Clusterer::splitComponent()`) — never a min over all member pairs of the
  sub-cluster. Because every anchor is an accepted component edge, a
  sub-cluster's similarity is ≥ its parent component's running minimum.
  A group whose members share one `structuralHash` reports 1.0 and is
  stamped exact (`Clusterer::splitComponent()`).
- **Component similarity** (pre-split — used with splitting off, and as
  the residue measure below) = a per-component running minimum
  accumulated by `Clusterer::cluster()` during the union-find edge walk,
  in O(edges) with an O(1) lookup at emission (`Clusterer::cluster()`); the old O(k²) all-member-pair rescan is gone.
- **Residue handling** (the old-behavior escape hatch): a ball below
  `minSplitSize` dissolves into a residue pool. ≥ 2 residues form one
  cluster carrying that pre-split running-min similarity (`$legacyMinSim`);
  a lone straggler tethers to the group holding its strongest accepted
  edge (ties → earliest group) and contributes that edge's score as its
  group-link anchor (`Clusterer::splitComponent()`).

The split consumes only the materialised edge list (`Cluster::$pairs`),
so membership runs on the composite tier truth that actually accepted
each pair — never CoherenceAnalyzer's raw-Jaccard basis.

## F3 mass-bound pre-filter (candidate generation, default on)

For two n-gram multisets A and B, `S = Σ_v min(A(v), B(v))` is an
upper bound on their multiset intersection — and the Jaccard and
containment gates that later score the pair are both **monotone
increasing** in that intersection (`J = S / (|A|+|B|−S)` rises with
S; `C = S / min(|A|,|B|)` rises with S). A bound on S is therefore a
bound on every downstream verdict: if no reachable S can clear the
thresholds, the pair cannot become an edge and is skipped before any
scorer sees it. This is the lossless memory lever of the "80 GB story"
in `docs/old/improve_logic_info.md` §3 (lines 672–726): the candidate
stream, not the scorer, is what storms exhaust.

Implementation (`Clusterer::generateCandidatePairs()`, armed by
default): the postings walk already skips grams above `max_df`, so the
exact shared sum is only computable over the PASSING grams. The bound
credits the discarded part anyway: `skip[p]` is p's total mass in
df-FAILING grams, and for a proposed pair

    ub = min(massMin, sharedPass + min(skip[a], skip[b]))  >=  S

because the df-failed contribution to S is at most the smaller block's
skipped mass. The pair is killed unless ub (plus a 1e-9 relative
hairline) reaches `needJ = t·(massA+massB)/(1+t)` or — when optional
blocks are enabled — `needC = containmentThreshold·massMin` while the
exact size-ratio gate holds. Pairs whose `structuralHash` matches bypass
the kill path entirely: the scorer's exact-hash short-circuit mints
those edges at 1.0 without ever reading the bags. The per-candidate
tables (`sharedPass`, `mass`, `skip`) come from
`NgramInvertedIndex::candidatesWithSharedMass()`, which walks the same
postings in the same order as `candidatesFor()` and keeps a build-time
bag snapshot per block (copy-on-write: nothing mutates indexed bags
during enumeration; the guard rewrites only CLONE views).

Losslessness contract: with the filter ON, the emitted candidate stream
is an exact ORDERED SUBSEQUENCE of the OFF stream, and only pairs full
scoring would REJECT are removed — the edge set, cluster membership
and every downstream artifact stay byte-identical ON vs OFF. Pinned by
`tests/Unit/Clustering/CandidateMassFilterTest.php` (edge byte-identity
across keep/kill/mixer corpora; every killed pair re-scored against the
real gates; IR/ML inertness arms; guard-bypass and non-resurrection
arms; budget survivor semantics) and
`tests/Unit/Index/NgramInvertedIndexMassTest.php` (brute-force oracle
over all bound inputs). Interaction matrix: inert when the IR tier, the
behavioural tier or the ML sidecar is armed — those arms judge over a
different bag species, the canonical-AST dataflow overlap, or external
feature vectors, and any of them can accept a bound-killed pair (the
serial arming test is `!irScoring && !behaviouralScoring &&`
`mlPairClient === null`); guard-injected
pairs bypass the bound by design (the "never lose a pair today's
run even considered" law). Operator escape hatch: `candidate_mass_filter`
(boolean, default true) in the root config file only — deliberately no
CLI flag, the `max_ted_size` precedent: a correctness-audit switch is a
config responsibility, not an argument people paste into scripts. A
root-only refusal: per-directory values would make one run emit
differently-filtered subtrees (cache-key incoherence), so the key is
refused at `.phpdup.json` discovery.

Selectivity: §3 measured 42.5x/46.0x pair reductions (2.17–2.35% of
enumerated pairs kept) with 0 of 640k true edges lost on phlix-style
corpora. A scaled synthetic stress corpus (8,680 blocks: 80 hub storms
of 50, 60 planted clone families, 2,000 oversized unrelated pairs, 200
singletons) keeps
1,680 of 101,680 enumerated pairs — 60.5x — with 0 of 5,001 sampled
kills accepted by full scoring and a 27.1s → 3.7s (7.3x) engine
wall-clock while cluster fingerprints stay byte-identical.

## Forced-symbol lane (`--symbols`, default off)

The natural stream only ever proposes pairs whose n-gram bags MEET —
two blocks sharing no surviving n-gram never get scored, however
strongly their names agree. `--symbols` (root config
`symbols_forced`) opens a second door. `ClusterStage` builds a
`SymbolIndex` over the FINAL `BlockIndex` — after cohort expansion,
master-side, so nothing crosses the worker wire
(`ClusterStage::iter()`) — and hands it to the
Clusterer as `forcedSymbols`. The same knob (`Config::$symbolsForced`)
is bound into the cluster-cache key (`ClusterStage::cacheConfigKey()` via `Config::cacheFingerprint()`): an armed
run mints different cluster sets, so no snapshot may replay across
postures.

Which pairs get forced (`SymbolIndex::build()` in `src/Index/SymbolIndex.php`): three reason routes over
symbol-bearing declarations — `name` (same case-folded function or
method name across different owners), `class` (twin short class
names), and `basename` (named blocks from files sharing a file
basename) — minted in that priority order. Fragments and control
blocks carry no symbol identity and are invisible to the index. Magic
`__*` names never pair through the name/basename routes (language
protocols, not duplication evidence); the class route is the
deliberate exception — twin constructors of twin classes are the
signal, not the magic name. Deterministic noise caps drop over-large
groups whole, before any pair is minted (`SymbolIndex::collect()`):
more than 12 distinct owner sites per key (`MAX_GROUP_SITES`) or more
than 32 pooled blocks (`MAX_GROUP_BLOCKS`) is a quadratic flood, not
evidence — a twin 60-method file pair would otherwise contribute
~3,600 forced candidates from one key. The emitted list is canonical
(`lo < hi` strcmp), deduped, and sorted by (reason, lo, hi), so the
injection order never depends on index insertion order.

Stream position and discipline (`Clusterer::generateCandidatePairs()`): forced pairs
yield FIRST — a deterministic sorted prefix ahead of the natural
enumeration — and share the base `$seen` dedup map, so a pair the
natural stream would also propose is consumed once, at its forced
slot, and counted once against `candidateBudget`. They bypass every
pre-filter — the inverted index, `max_df`, and the F3 mass bound are
doors they never enter, and the fragment rules below cannot apply to
them (forced pairs are named-declaration pairs only) — but NOT the
scoring: each forced pair rides the regular pair-score cascade at its
REAL similarity, so a below-floor pair contributes evidence (the
SymbolDuplication merged/shadow architectural rows, see `docs/CLI.md`
`--symbols`), never an edge. Disarmed (the default,
`forcedSymbols = null`) the stream is byte-identical; under `--debug`
the lane announces `symbols: injecting N forced candidate pairs`.

## LSH/Bloom candidate tier (`--lsh-tier`, default off)

once-S163 (owner ruling 2b, GAP-02) wired the long-held-back LSH tier as
an opt-in SECOND DOOR into candidate generation: CLI `--lsh-tier` (argv
twin of the root config key `lsh_tier`; per-directory values are refused
at `.phpdup.json` discovery — candidate generation is a global pair
space, same class as `symbols_forced`). When armed, after the n-gram
inverted index (and the §5a R-4 guard lane)
`Clusterer::generateCandidatePairs()` additionally builds the MinHash
band index (`LshIndex`: two blocks colliding in any band of their
`MinHashSignature` become candidates) and the Bloom-filter index
(`BloomCandidateIndex`) over the same `BlockIndex`, and merges their
candidate lists BEHIND the base merge (`Clusterer::generateCandidatePairs()`). Tier
pairs enter through a door the `max_df` and F3 screens never open — the
guard-injection precedent: they bypass those doors but NOT the
discipline. Every appended id rides the fragment suppression, the
canonical `(lo, hi)` key, the shared exactly-once `$seen` map and the
`$candidateBudget` in the SAME loop, so the budget law holds by
placement and the tier never needs its own `exceeded()` voice; each pair
then scores through the regular cascade at its REAL similarity —
evidence, never a forced edge. Under `--debug` the lane announces
`lsh-tier: injecting N additional candidate pairs (MinHash bands + Bloom
overlap)`. Off (the default): neither index is constructed and the
candidate stream is byte-identical. Cache law: `lshTier` is bound into
the cluster-cache config key (`ClusterStage::cacheConfigKey()`) — an
armed run mints different cluster sets, so no snapshot may replay across
postures — and deliberately NOT into the pair-score batch key: per-pair
verdicts are tier-invariant (the scorer sees the same live bags whoever
proposed the pair). Same prophylactic binding posture as `symbolsForced`
above.

## Fragment-suppression rules (candidate stream, fragment runs)

When the kinds roster opts into `fragment` (item 2.1 — mined 3..40
statement runs, opt-in only), the n-gram candidate stream gains three
structural exclusions INSIDE the enumeration itself
(`Clusterer::generateCandidatePairs()` — extent-map setup and the per-pair guard leg). Unlike the F3 bound these are not a lossless pre-filter over
a verdict the scorer would have reached anyway — they encode that
certain bonds are structure, not duplication evidence:

- **(i) Same-file overlapping runs.** Two fragments in the same file
  whose line ranges overlap are nested or adjacent windows of ONE
  statement list — the list re-presenting itself, which says nothing
  the chain of rows does not already say.
- **(ii) Key nesting.** A fragment's `fragmentKey` is the `'~'`-joined
  per-statement structural keys of its run, so a key that starts (or
  ends) with the other key plus the separator means one run literally
  EXTENDS the other along the list — the nested-family class. The
  suppression pass deliberately keeps a falling-support chain (5, 4,
  3… sites) apart: nested bags share most of their mass (~0.9
  measured), so an n-gram edge would re-dilute every row of the
  chain. Exact-key twins (`$ka === $kb`) stay ALLOWED — the same run
  mined from two different lists is precisely the finding.
- **(iii) Fragment against its host.** A fragment paired with a
  same-file non-fragment block whose range it overlaps: the window is
  a CUT OF that declaration. Union-Find and the medoid split already
  surface the block families; an n-gram edge here only drags
  fragments into declaration components and dilutes the stitched
  rows.

Posture: the extent maps are built ONLY when the run actually minted
fragments (default corpora pay one scan and a null check, and the
enumeration stays byte-identical); the guard covers every arriving
pair — base suggestions and guard-injected ones alike; and
because the lane only REMOVES, the F3 section's ordered-subsequence
law (budget and mass bound both counting the surviving stream) is
untouched.

## APTED pre-filters

APTED (the tree edit distance) is quadratic. Before paying for a pair:

- **Size-delta gate**: `|nodeCount(a) − nodeCount(b)| >
  ceil((1 − threshold) × max(nodeCount(a), nodeCount(b)))` → refuse.
  The absolute value is load-bearing (older prose wrote the difference
  without it, which reads as never tripping when b is the larger tree).
  The "no number of matches could close the gap" law behind this gate
  is the UNIT-cost identity; under `semantic` weights it degrades to a
  cheap conservative screen (see `docs/adr/0003-similarity-stack.md`).
- **Worst-case cost**: the similarity denominator is the LARGER of the
  two trees' weighted worst-case sums — `max(worst(a), worst(b))`, each
  side the sum of that tree's per-node costs under the active
  `EditCostModel` (`AptedDistance::similarity()`, eng-04). Under
  `default` (unit) costs each worst equals its own `nodeCount`, so the
  denominator is `max(nodeCount(a), nodeCount(b))` and the arithmetic is
  bit-identical to the pre-eng-04 default lane; under `semantic` costs
  the node-count-maximal tree is NOT necessarily the larger sum (a
  node-cheap/call-heavy tree can out-sum a node-rich/literal-cheap one).
  ORDER-FREE BY LAW: the pre-eng-04 denominator selected whichever tree
  had MORE NODES (first argument wins equal counts), so under the
  semantic model `sim(a,b) != sim(b,a)` — a flip case could mint an edge
  in one orientation and refuse it in the other (the id-order sensitivity
  eng-04 disclosed when it landed; both orientations agree today). The
  banded DP runs against `ceil((1 − threshold) × max(worst(a),`
  `worst(b)))`; a distance that cannot land inside the band comes back as
  REFUSE, never as a normalized saturation value.
- **Shapelet sketch**: a 64-bit histogram over `(nodeType, depth)` buckets
  (depth saturates at 63). Sketch similarity = Hamming-based overlap. If
  it falls below `threshold / 2` (a loose bound — tree-edit similarity is
  upper-bounded by bucket overlap) the pair is refused without an APTED
  run. Computed in one tree walk per tree, cost is cached by tree size.

Both gates are evaluated at the top of every entry path (cold or
memo-warm), so the tuple memo can never serve a verdict the gate would
have refused. Under the `default` edit-cost model these are pure
performance optimisations; they change nothing about which pairs
eventually score. The shapelet gate is skipped for `threshold = 0`
callers.

## Containment similarity

`ContainmentSimilarity` answers the "one block is a near-subset of the
other" question directly, and is the tier-3 scoring mechanism (see
ADR-0003).

- **Containment** = `|A ∩ B| / min(|A|, |B|)` — multiset intersection over
  the smaller bag's total mass. In `0..1`; 1.0 means the smaller bag's
  n-grams are all present in the larger one.
- **Size ratio** = `min(|A|, |B|) / max(|A|, |B|)` — how comparable the
  bags are in mass (prevents pairing a 1-line block with a 100-line one).

The Clusterer accepts a pair when containment ≥ `optional_blocks.containment`
(0.85) AND size ratio ≥ `optional_blocks.min_overlap` (0.6). Both bounds are
measured over n-gram multisets (bag *mass*, not raw token counts):
`{ a(); b(); }` vs `{ a(); b(); c(); }` lands high containment with a reduced
size ratio, while a same-size reorder lands high on both; AntiUnifier's LCS
pass (step 3 of anti-unification.md) does the statement-level alignment.

## IR tier (`--scorer=ir`, default off)

Pairs unclaimed by the AST-level tiers above (the Jaccard / containment
band) are re-scored with an intermediate-representation token bag. The
`IrLifter` lowers a block AST to a compact token sequence: variable
references, literal values and the call/assignment/operator ops are
emitted with the same stable grammar on both sides, so
structurally-similar-but-AST-divergent clones (differently nested,
same read-compute-write shape) end up with overlapping token bags.

`NgramFingerprint` then fingerprints the sequence exactly as it does the
AST token stream, and Jaccard scores the pair; `ir_threshold` (0.85 by
default) gates the edge (which carries the `ir` tier). The stage is a
cheap extra chance for type-4-adjacent clones without paying tree cost
(the behavioural and ML arms follow it).

## Behavioural tier (`--scorer=behavioural`, default off)

The tier-4 lens (once-S162, owner ruling 2026-12-03 arm b): a pair the
structural/IR lenses rejected is judged by behavioural overlap over the
two CANONICAL ASTs — the type-4 dimension the bags cannot see (switch vs
match, foreach vs array_reduce, recursion vs iteration: syntactically
different, computing the same observable I/O).
`BehaviouralSimilarity` scores the overlap of the dataflow summaries
`DataflowSummarizer` derives from each tree, weighted across its bands:
var-name intersection (weight 1), call-name multiset Jaccard (2 — the
strongest baseline signal), return-shape Jaccard (2), matching
side-effect flag (1), and DB op-tag multiset Jaccard (2 — the tag shape
collapses library/extension swaps, so an Eloquent two-read/one-write
function clusters with the equivalent PDO one regardless of call-name
overlap). With a `ControlFlowGraph` injected — which both production
engines do when armed — a CFG-shape band adds 1 − Σ|Δ| ÷ Σ(a+b) closeness
over the branches/loops/returns/throws/catches counter vectors (band-
local empty law: no control flow on BOTH sides carries no evidence and
is skipped; one-sided structure scores zero on the band and penalises
the pair). At or above the floor — `Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD`
(0.85), an internal constant with no CLI flag and no config key: the
scorer value alone arms the lens — the pair emits a `behavioural` tier
edge weighted by the score, so the Ranker distinguishes strong from
marginal matches (same tier semantics as the IR arm). The arm is mirrored
byte-for-byte in both engines; a block whose canonical was never
normalized carries no behavioural evidence and the arm skips it (the IR
lift-failure precedent, never a fatal where there was silence).

## ML pair tier (`--ml-pair-url`, default off)

The final fallback before rejection is an external pair-similarity
model: `MlPairClient` POSTs a `PairFeatures` token-bag vector
(from `PairFeatures::extract()`) to `<url>/score-pair` and
reads a similarity score back. At or above `ml_pair_threshold` (0.80) the
pair gets an `ml` tier edge weighted by the score; **null** (server
unreachable) means no edge is added — the pair is silently treated as a
non-match.

`PairFeatures` (and the client) never carry raw source text, names,
or file paths — the request body is structural signal only (node counts,
operator/statement histograms, Jaccard floor, bag sizes, …) so the
sidecar sees no proprietary logic. Sidecar deployment is local-only in
practice: the transport gate refuses the private families by default
(SSRF posture, see `docs/ML.md`), the request is a plain POST, and a
private address family needs the opt-in `ml_pair_allow_private` — root
config key or its argv twin `--ml-pair-allow-private` (registered at
shell-S43; both merge into the one pair-admission door). The model is
an oracle, not an authority:
it only ever ADDS an edge the AST tiers declined,
never re-weights or removes an existing one.

## Union-Find

Path-compressed Union-Find maps block IDs to roots; each connected
component (set of blocks linked by edges accepted above) becomes one
cluster before medoid splitting. (The old daisy-chain over-merge it
could not see past is precisely what the default medoid split closes.)

## Cache

`ClusterCache` (on by default): every finished run saves a summary
(cluster list + the corpus fingerprint); the next run checks
whether corpus + config match the saved state — if yes, the heavy
work (candidate pairs, Jaccard, APTED, containment, union-find, split)
is replaced by a snapshot replay.

On a re-run over an unchanged corpus the cache hit replays the
cluster set into the pipeline state and zeroes the cluster-stage
timing. What it does NOT do is skip Refactor: the stored payloads are
stripped of their `generalizedAst` by design, so on every hit the
RefactorStage re-runs anti-unification fresh against the replayed
members. "On re-run over unchanged corpus, skip Cluster + Refactor
stages entirely" is what this section used to promise; the second
half was never true of the shipped pipeline (dated erratum below).

Cache key components (`sha1(serialize(...))` over the full bound
list, any change invalidates wholesale). The ClusterCache config key
(`ClusterStage::cacheConfigKey()`) binds `similarityThreshold`,
`treeThreshold`, `maxDocumentFrequency`, every `optional_blocks.*`
knob (enabled, containment, min_overlap, max_per_cluster, and the
min_segment_length field — bound even though it is unread, see the
anti-unification doc), `exactOnly`, `lazyAst`, `ngramSize`,
`fingerprintIdMode`, `maxTedSize`, `tedWeights`, `scorer`,
`irThreshold`, `mlPairUrl`, `mlPairThreshold`, `lowMemory`, the
medoid-split constants, `allowedKinds`, `windowOversized`,
`honorGitignore`, `symbolsForced`, `lshTier` (the five-knob pair-tier
binding completed by shell-004/shell-019, plus the once-026 lowMemory
and the kind-set additions; the `windowOversized`/`honorGitignore`
legs joined at item-1.2/5.2, `symbolsForced` at item-3.4, `lshTier`
with the LSH candidate tier). The per-file IndexStore config key
(`PreprocessStage::indexStoreConfigKey()`) binds the extraction-shape
fields `minBlockSize`, `maxBlockSize`, `normalizationMode`,
`dbAware`, `trinityCollapse`, `dbSymbolsMethods`, `dbSymbolsFunctions`,
`idiomMining`, `callSequence`, `literalCensus`, `normalizationPlugins`,
`perDirectoryOverrides`, and shares `ngramSize`, `scorer`,
`fingerprintIdMode`, `allowedKinds`, `windowOversized`,
`honorGitignore`, `lowMemory` with the cluster list above — the four
late additions on the cluster leg are `windowOversized`,
`honorGitignore`, `symbolsForced` and `lshTier` (joined in that order:
items 1.2/5.2, then item 3.4, then the once-S163 LSH tier): the first
two ride BOTH keys, while `symbolsForced` and `lshTier` are
cluster-leg only — they bind no IndexStore key, because they move WHICH
pairs enter scoring, never which blocks a file yields. Each addition was a
key-namespace change only — no parser-version bump; new headers
self-invalidate old snapshots cleanly (the ClusterCache header sits at
`cluster-cache-v5-framing-nul`; the per-file IndexStore header roster:
`parser-v6-namesentinel`).

The corpus half of the key is the sorted `file|structuralHash` token
list hashed to `corpus_hash` — block IDs are NOT in the key
(the pre-v4 text named a `sorted (block_id, file, structuralHash)`
list; ids left the key when they became content-derived, dated
erratum below).

The cluster cache is NOT consulted at all when `--exact-only` is set,
when `incremental` is off, or for `--diff-base` runs (the snapshot is
keyed on the pre-cohort block set, so a diff-scoped replay would serve
clusters from files outside the changed cohort — shell-018 posture).
The per-file IndexStore caching upstream is unaffected by `--diff-base`
(scope-free by construction). `--no-cache` disables both stores. The
gc sweep prunes dormant entries at load time
(`CacheGc::HORIZON_DAYS` — a constant, not a config key), so it moves
which files a store still holds, never what a key binds: no roster
entry.

## Parallelism

`--workers` (default auto) parallelises the preprocessing and pair-scoring
stages via `pcntl_fork`. `WorkerPool::runStreaming()` splits the item list
into one balanced chunk per live worker (after `clampWorkers` bounds the
fork set — an oversized `--workers` yields fewer, bigger chunks, never one
child per record) and streams each chunk's result rows back to the parent
as the workers produce them. The pool keeps the task closure in-process —
no forks at all — on non-`pcntl` platforms, with `workers = 1`, or when
the item list is smaller than `WorkerPool::MIN_PARALLEL_ITEMS` (8 —
FILES on the preprocessing path, candidate pairs on the scoring path).

**The pair-scoring fork gate has three arms (once-072).** The stage
decides once, when the first candidate buffer fills — generation closes
or the resident list reaches the fill ceiling — in
`ClusterStage::scoreCandidateWindows()`. The fork path runs only when
ALL of: `WorkerPool::isAvailable()`, `workers > 1`, AND at least
`ClusterStage::PARALLEL_MIN_PAIRS` (64) candidate pairs generated —
all three conjoined, not the `workers > 1` branch older prose named
alone. Failing any arm the engine scores with the in-process twin of the
worker body, and the serial announcement names the missing arm
(`workers <= 1` / `pcntl not available` / `candidate pairs < 64` —
`chooseScoringTask()`). On the windowed driver the 64-pair
floor is compared against the pairs generated SO FAR, which equals the
final total once the stream closes or one window proves the floor — the
same arithmetic the old count-first batch path used.

**Scored rows batch at stream end (once-071).** When the fork path is
taken, fresh worker forks serve each resident window and results stream
back as produced — but the parent only COLLECTS: the loop appends every
returned edge to `$state->edges` and nothing merges while rows arrive.
Union-Find and the medoid-ball split run ONCE afterwards, over the
complete edge set, in `ClusterStage::formClusters()` — reached from
`iter()` only after the scoring generator ends. Parallelism is confined
to scoring; there is no live union-find.

**Twin parity — one closed gap, one shipped.** The in-process
`PairScoreWorker::score()` body mirrors the fork-zone cascade — the
size-delta, shapelet-sketch, `max_ted_size` and `similarityThreshold`
gates plus the containment/IR/behavioural/ML arms run identically in
both. The aggregate-budget divergence this section used to carry as
"known gap #1" is CLOSED (once-S39, php-dup-finder-once-063): BOTH legs
now charge each paid APTED verdict `size(a)×size(b)` node-pairs BEFORE
payment and halt loudly on the pair that would cross
`Clusterer::DEFAULT_MAX_TED_COST` (100,000,000 units) through ONE shared
text authority, `Clusterer::aggregateBudgetHalt()` — identical wording
from either engine, below the budget pair-for-pair identity to the
unguarded loop (fail-fast guard, not a filter). Ledger scope law: the
in-process twin scores the whole run on ONE instance, so its ledger is
the EXACT run-wide aggregate (serial-engine semantics, message and all);
each forked child enforces the FULL budget on its own inherited ledger,
the first breach throws in the child and the pool's error transport
kills the run loudly master-side — sound (a child breaches only when its
slice alone crossed the budget, which serial would also halt on) and
bounded, but not pair-exact: the run-wide worst case is
workers × budget before any child trips, and budget values below that
width are the operator's lever to tighten the fork leg. So the shipped
CLI IS covered by the aggregate guard on every leg, `workers > 1`
included. One divergence ships today, recorded as a report-only row,
not silently "fixed" by prose:

- A TED refutation on the forked path ends the pair at the gate
  (`continue`); the serial engine drops refuted pairs to the IR,
  behavioural and ML arms. A refuted pair therefore has a rescue lane
  in one engine but not the other.

## Complexity

- Candidate pair generation: O(total n-grams) build + per-bucket
  quadratic within the inverted index (bounded by `max_df`).
- Jaccard: O(bag sizes); cheap with early termination.
- TED: O(n²) per pair (bounded by `max_ted_size` per pair; BOTH engines
  additionally charge each verdict against the aggregate
  budget of `DEFAULT_MAX_TED_COST` node-pair units and halt loudly, on
  the shared `aggregateBudgetHalt()` text, at the pair that would cross
  it — once-S39; the fork leg's worst case is workers × budget, the in-process
  twin's is the exact run-wide aggregate).
- Union-Find: ~O(pairs × α(blocks)).
- Medoid split: O(k²) per component worst-case, where k = component size;
  the greedy pass keeps the practical cost near-linear for normal clusters.

## Known limits

- Same-branch pairs (both `a` and `b` nested in the same `if` that is itself
  inside a parent `Cluster`'s branch) are not currently split apart.
- The LSH/MinHash tier (`--lsh-tier`, once-S163 — see the LSH/Bloom
  candidate tier section) is an OPT-IN second door, not a replacement:
  the default candidate generator remains the full n-gram inverted
  index with `max_df` and `candidate_budget` as the load-bearing
  controls, and the Bloom lane itself is an O(n²) filter-overlap screen
  ("NOT a general-purpose replacement" per its own contract).
- ML pair tier: no embedding cache — the client returns null for every
  pair it cannot score (unreachable sidecar, total-deadline timeout, or
  a verdict the domain fence rejects) and keeps no last-good fallback;
  see `docs/ML.md`.

## Dated errata (2026-11-22 doc-truth wave)

- The cache section's "skip Cluster + Refactor stages entirely" (and
  the `(block_id, file, structuralHash)` key) described the pre-v4
  cache story; the shipped story is above.
- The size-delta formula appeared here without the absolute value and
  the shapelet walk was counted "per node" instead of per tree; both
  corrected in place.
- The medoid split was documented as default-off; `DEFAULT_SPLIT_CLUSTERS
  = true` ships on. The phase-1 dual-membership suppression rule was
  "all members emitted anywhere → bucket suppressed"; engine-054
  replaced it with the whole-bucket coverage rule described in step 1.
- This document used to show only hash/Jaccard/TED in the flow. The
  containment, IR, behavioural and ML tiers, the `jaccard-unverified`
  stamp, and the first-wins `jaccard` naming of confirmed pairs are now
  in the flow, the steps and the digraph. (The old exact-pair note —
  that the flow showed "empty exact pair evidence" — is itself now
  superseded: eng-01 made the exact ladder a budget-charged mint of real
  `exact-hash` rows, described in step (1).)

## Dated errata (2026-12-23 E-61 contract-refresh wave)

Seven claims in this document had drifted from shipped code; all seven
were re-derived against `origin/master` at exec time and corrected in
place (each carried in the E-61 commit body with its src venue):

- Step (1) said exact clusters carry an EMPTY `pairs` list routed to
  `buildExactPairs()`. `Clusterer::cluster()` now assigns
  `$cluster->pairs = $this->mintExactPairs($blocks)` (eng-01), a real
  C(n,2) ladder of `exact-hash` rows budget-charged BEFORE any row is
  allocated.
- The Parallelism "known gap #1" said the aggregate APTED budget guarded
  the SERIAL leg only. once-S39 closed it: BOTH engines charge
  `size(a)×size(b)` before payment and halt on the shared
  `Clusterer::aggregateBudgetHalt()` text (documented under Twin parity).
- The Known-limits flat denial of any LSH/MinHash banding was false
  since once-S163: the
  `--lsh-tier` MinHash/Bloom candidate lane ships (opt-in, root-only,
  `lshTier` bound into the cluster-cache key). It now has its own section
  and a corrected Known-limits entry.
- The behavioural tier (`--scorer=behavioural`, `Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD`
  = 0.85, once-S162) was absent from the flow, dot graph, step list and
  the F3 interaction matrix. It is now in all four, and the F3 arming
  test cites the real `!behaviouralScoring` term.
- The APTED "worst-case cost" bullet claimed the denominator was the sum
  of both trees' costs. eng-04 normalized it to `max(worst(a), worst(b))`
  — order-free, resolving the pre-eng-04 semantic-model `sim(a,b) !=
  sim(b,a)` flip case. Corrected in place.
- The "pre-1.4" era-tag named no artifact; the bare "1.4" refers to
  improve-logic plan item 1.4 (ruling §5b, the medoid-ball-split landing
  commit), not a schema or package version. Spelled out.
- The Cache section said "the last two of the four late additions are
  cluster-leg only" without naming the four. The four (`windowOversized`,
  `honorGitignore`, `symbolsForced`, `lshTier`) are now enumerated with
  which ride both keys and which are cluster-leg only.
