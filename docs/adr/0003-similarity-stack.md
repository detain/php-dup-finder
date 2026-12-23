# ADR 0003 — Three-tier similarity stack

**Status**: accepted
**Date**: 2026-05
**Amended**:

- 2026-11 (engine-S31c catalog close-out: tier-3 wiring truth,
  normalization policy absorbed from the deleted marker classes).
- 2026-11-21 (once-S32 advertised-surface parity: flag token retired
  from the prose, dated erratum appended).
- 2026-11-22 (once-S68 doc-truth wave: the tier-fallthrough story is
  rewritten to the cascade both engines run today, the size-delta
  pre-filter gets its unit-cost proviso (DA-14), and a cost-ceilings
  section documents the aggregate APTED budget (engine-S10) and the
  first-wins tier vocabulary (engine-S15)).
- 2026-12-04 (once-S163, owner ruling 2b: the opt-in `--lsh-tier`
  candidate door ships as a second pair mint beside the n-gram
  inverted index — the scoring tiers above are unchanged and
  flag-off output is byte-identical; full text in the dated
  Amendment section below).
- 2026-12-05 (once-S162, owner ruling 2026-12-03 arm b: the planned
  type-4 tier ships as the `--scorer=behavioural` opt-in; the tier
  vocabulary grows the `behavioural` value; the erratum's "until a
  flag ships" path-forward is realized — under the scorer knob's
  value set, not its own long option.)
- 2026-12-23 (E-67, once-113 + once-145: the pre-filter gating
  sentence is split per-gate to the `AptedDistance` reality — the
  size-delta screen runs unconditionally and is only arithmetically
  inert at `threshold = 0`, while the shapelet screen alone carries
  the explicit `threshold > 0.0` guard; and the amendment ledger
  closes under one header, with the once-S163 row arriving here
  after its own body section).

## Context

A single similarity score doesn't generalise across all clone
types. Type-1 / type-2 (token-level) clones, type-3 (with gaps),
and type-4 (behavioural-only) need different scorers — but running
the most expensive scorer on every pair is unaffordable on real
corpora.

## Decision

Three tiers, run in increasing cost order with early rejection:

```
Tier 1: Jaccard over n-gram bag       (cheap; rejects most pairs)
Tier 2: Tree-edit distance (APTED)    (expensive; only on Jaccard hits)
Tier 3: Containment                   (type-3 fallback; the only always-on tier-3 scorer)
Opt-in: Behavioural                   (type-4 — WIRED behind --scorer=behavioural, once-S162; see Tier-3 fallbacks)
```

Tiers 1–3 carry configurable thresholds; the opt-in behavioural tier
is gated by its own internal constant instead (see below), and the
"Each tier's threshold is configurable" claim of the original decision
holds for the always-on stack only. The cascade, as shipped in
BOTH scoring engines (verified 2026-11-22 against
`Clusterer::scorePairsSerially` and `PairScoreWorker::score`):

- Identical structural hashes mint the `exact-hash` tier without
  scoring.
- Pairs that cross tier 1's threshold proceed to tier 2 — behind the
  per-pair `max_ted_size` gate: over-cap pairs mint a
  `jaccard-unverified` edge instead of paying APTED.
- Pairs that cross tier 2's threshold contribute an edge weighted
  `min(jaccard, ted)` and tiered `jaccard` — the tier records the
  lens that FOUND the match (first-wins policy, engine-S15). No
  engine mints a `ted` tier: the `MatchTier::Ted` enum case is
  deleted and the vocabulary is exactly `exact-hash | jaccard |
  jaccard-unverified | containment | ir | ml | behavioural` (the
  last value minted only when `--scorer=behavioural` arms the tier;
  pinned by
  `TedSizeGateTest::testTierVocabularyMintsNoPhantomTier`).
- Pairs tier 2 REFUTES do NOT fall through to `ContainmentSimilarity`
  — that was the old prose, and it was wrong twice over: it asserted
  a tier-2 fall-through that does not exist, and it gave
  `ContainmentSimilarity` the wrong consumer. The containment lens
  weighs pairs tier 1's Jaccard gate REJECTED, when
  `optional_blocks.enabled`. The refuted lane stays closed to it by
  design: containment ≥ jaccard for every pair, so bag evidence
  re-acclaiming what the tree refuted would mute the tree tier on
  every nested-shape pair. A TED refutation still drops the pair to
  the IR and ML arms — engine-S15 made the refuted lane rescuable by
  genuinely different lenses — but only on the SERIAL engine: the
  fork `PairScoreWorker` still `continue`s past every arm on a TED
  refutation (twin gap, report-only row).
(The former prose named a CLI long-option flag for the behavioural
leg — no such flag exists and never shipped; the engine-S31c catalog
close-out corrected the claim, and the once-S32 erratum below records
its removal from this document's text. The 2026-12-05 amendment
realizes the tier under the existing scorer knob's value set instead:
`--scorer=behavioural` (root config key `scorer`), never a new long
option. Optional IR-tier, behavioural-tier and ML-pair scorers exist
behind `--scorer=ir` / `--scorer=behavioural` / `--ml-pair-url`; they
extend the cascade rather than the three tiers of this decision.)

## Tier-1 pre-filters

Before invoking APTED, two more cheap pre-filters trip:

1. **Size-delta**: if `|size(a) − size(b)| > ceil((1 − threshold) ×
   max(size(a), size(b)))`, no number of matches could close the gap
   → skip linearisation. The absolute value is load-bearing (the old prose
   stated the bound without it, which reads as never tripping when
   b is the larger tree). The "no number of matches" law is a
   UNIT-cost identity: under `default` weights every unmatched node
   costs exactly 1, so the count gap lower-bounds the edit cost
   directly. Under `semantic` weights node costs span 0.5–2.0
   (scaled to integers ≥ 1 by the ×2 quantiser), so the count gate
   is a cheap conservative screen, not the exactness law for the
   weighted lane — that role belongs to the banded DP normalizing
   against the weighted worst-case cost of the trees themselves.
2. **Shapelet sketch**: 64-bit (node-type, depth) histogram. Pairs
   with overlap < threshold/2 can't possibly be that similar →
   reject in ~10 ALU ops.

The two gates arm differently per screen (verified against
`AptedDistance.php:240` and `:250`, 2026-12-23): the size-delta test
runs UNCONDITIONALLY — there is no threshold guard around it — but at
`threshold = 0` its budget is `ceil(1.0 × max(size))`, which no pair
of positive tree sizes can exceed (zero-size pairs are settled above
the gate), so the screen is arithmetically inert for exact-match
callers. The shapelet screen is the one gate with an explicit
`if ($threshold > 0.0)` guard: it simply never runs for them. The
old prose ("These are gated to `threshold > 0`") conflated the pair;
the outcome it promised — exact-match callers (`threshold = 0`) see
no behavior change — holds, but through per-gate mechanics (one
inert by arithmetic, one skipped by guard), not one shared gate.

## Tier-2 weighted costs

`AptedDistance` accepts an `EditCostModel`:

- `default` — unit costs (legacy).
- `semantic` — method calls = 2.0, control flow = 1.5, literals =
  0.5, everything else = 1.0. Better proxy for behavioural
  similarity.

Costs are quantised to small integers (×2 scaler) so the DP stays
int-only. The admitted model reaches BOTH engines: shell-S14 threaded
the cost table into `PairScoreWorker`'s constructor, closing the
window where the serial Clusterer honored `--ted-weights` while the
fork zone scored gate survivors on hardcoded defaults (the stale
"mirrored byte-for-byte" promise in the serial loop's comment was
corrected with it — once-028).

## Cost ceilings

Two budget gates bound the expensive leg (engine-S10 era, verified
2026-11-22):

- **Per pair** — `max_ted_size` (config key, root-only, default 800
  = the extraction ceiling, so inert unless lowered): over-cap pairs
  mint `jaccard-unverified` instead of paying APTED. Applied
  identically by both engines.
- **Aggregate** — `Clusterer::DEFAULT_MAX_TED_COST = 100,000,000`
  node-pair units. An INTERNAL constant: no CLI flag, no config key
  (plan direction). The serial `Clusterer::scorePairsSerially`
  charges `size(a) × size(b)` for every verdict it is about to pay,
  and when a pair would carry the accumulator past the cap it throws
  a loud `RuntimeException` naming the budget, the running total and
  the ways forward — halt BEFORE paying, never truncating
  mid-corpus. The clock never enters the accumulator, so below the
  cap the edge list is pair-for-pair identical to the unguarded
  loop. Scope (restated 2026-12-05 to the once-S39 truth; the
  engine-S10 text claimed the serial surface alone): both lanes
  guard. The serial accumulator above is run-wide and serves the
  library direct API; every CLI leg — fork pool and in-process twin
  — scores through `PairScoreWorker`, which charges the same
  `size(a) × size(b)` per verdict BEFORE payment on a per-instance
  ledger (the once-S45 scalar pattern; exactly run-wide on the
  single-instance twin), shares the constant, the
  `Clusterer::UNLIMITED_TED_COST` sentinel and the shared
  `Clusterer::aggregateBudgetHalt()` text authority — a fork-twin
  breach reads byte-identical to the serial halt (parity pinned), the
  text riding the pool's `__error` frame on the fork-pool leg. The
  worker rides the built-in default: ClusterStage passes no override
  (the operator-key leg is once-S39's recorded follow-up row).

## Tier-3 fallbacks

- `ContainmentSimilarity` — for type-3 clusters where one block is
  a near-subset of the other. LIVE: this is the only tier-3 scorer
  the Clusterer instantiates.
- `BehaviouralSimilarity` — for type-4 (behavioural) clusters.
  WIRED as the Tier-4 opt-in (once-S162, owner ruling 2026-12-03
  arm b): armed with `--scorer=behavioural`, both scoring engines run
  it as the cascade's last structural reject — after the tier lenses
  (and the IR arm) refuse a pair, the two canonical ASTs are scored
  on var/call/return Jaccard + DB-op tags + the side-effect flag + a
  `ControlFlowGraph` counter-shape band (the CFG is constructed only
  when armed; unarmed runs and the class's own catalog tests score
  byte-identically to the pre-wiring formula). Accepted pairs mint
  `behavioural` edges weighted by the behavioural similarity.
  - **Threshold**: `Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD` = 0.85,
    one public constant shared by both engines — deliberately no CLI
    flag and no config key (the engine-S10 internal-constant
    precedent), so the "each tier's threshold is configurable" claim
    is scoped to the always-on stack above.
  - **Budget (acceptance 3, verified against the counting legs)**:
    the tier is placement-inert under `--candidate-budget`.
    `Clusterer::generateCandidatePairs` counts each pair at yield
    (`$yieldCount++` on both the forced and natural legs, throwing
    `CandidateBudgetException::exceeded` past the cap) strictly
    UPSTREAM of every scoring arm; the behavioural arm consumes the
    already-counted pair stream and mints no pairs of its own, so
    tier pairs ride the budget like every other candidate source —
    the cap never needs a tier-specific amendment.
  - **Engine parity**: wired on BOTH legs (serial
    `Clusterer::scorePairsSerially` and fork `PairScoreWorker::score`);
    it inherits the fork's documented twin gap unchanged — pairs the
    fork refutes on the TED budget `continue` past every downstream
    arm, `ir` included, behavioural now named alongside them.
  - **Mass-filter posture**: arming the tier disables the F3
    candidate mass bound (same escape the IR and ML lenses take — a
    bag-light type-4 pair is exactly what the bound kills).
  - **Report-gate visibility (measured at wiring, 2026-12-05)**: a type-4 clone
    shares few textual lines, so its cluster can land under the default
    `--min-impact 20` report gate and never reach a payload even though the
    edge was minted — hunting behaviourals means lowering that gate. The
    tier itself stays budget-neutral upstream: acceptance 3 above is about
    pair generation, untouched by this report-stage posture.
  The class stays dual-use: the engine-S31a catalog tests keep pinning
  the unarmed formula.

## Normalization beneath the stack

Every tier above scores *normalized* ASTs, so the normalization
policy belongs with this decision. It used to be stated by two
marker classes with zero production references
(`Normalization\LiteralCanonicalizer`,
`Normalization\NameCanonicalizer`) whose `PLACEHOLDER_*` constants
duplicated literals inlined in `Normalizer` — pure drift risk; both
were deleted by the engine-S31c catalog close-out. The accurate
policy, as `Normalizer` implements it today:

- **Literals** (default + aggressive modes): string values →
  `__STR`, integers → `0`, floats → `0.0`; interpolated-string parts
  collapse to `__STR`.
- **Names** (aggressive mode only): call, property and class
  identifiers become NAME-STAMPED sentinels — `__CALL_<name>`,
  `__PROP_<name>`, `__CLASS_<name>` — injective on the identifier
  space, so branch-role-swapped pairs can no longer re-deal into
  byte-identical streams (engine-002). The deleted markers' prose of
  first-occurrence `__CALLn` ordinals and a `__KEY` sentinel
  described the pre-engine-S02 scheme: ordinals were replaced by
  stamps, and the `__KEY` case was never implemented (engine-S02a
  report-only row, folded here).
- **Structural functions keep their names** — `isset`, `empty`,
  `unset`, `count`, the five closed predicates `is_array`, `is_null`,
  `is_string`, `is_int`, `is_numeric`, `array_map`, `array_filter`,
  `array_reduce`, and the synthetic `__DB_<OP>` tokens emitted by
  `DbOpCanonicalizer` (`Normalizer::isStructuralFunction()` is the
  list). The keep-list is a closed enumeration, not an open pattern:
  an `is_`-prefixed call missing from it is name-stamped like any
  other function, so widening the set means editing that one list.
- **Variables keep first-occurrence ordinals** (`__V0`, …) on
  purpose: local-name agnosticism is the mode's contract and
  variable slots carry no cross-block identity claim.
- Downstream, the n-gram fingerprint and APTED label passes fold the
  name stamps symmetrically via `Util\IdentifierIds`.

## Consequences

- Pair scoring stays linear-ish in corpus size for typical
  duplicate densities.
- Adding a new scorer = adding a new tier or extending an existing
  one — no centralised dispatch to refactor.
- Each scorer is independently testable and benchmarkable.

## Erratum 2026-11-21 — advertised-surface parity (once-S32)

- The pre-amendment text of this decision documented a CLI
  long-option flag gating the behavioural (type-4) tier. No such
  flag exists, never shipped, and was never accepted by
  `src/Cli/Command.php`. The engine-S31c close-out corrected the
  claim in prose; this pass retires the literal flag token from the
  ADR text entirely, so a grep for it no longer hits a tree where
  the flag does not exist (the exact former token is preserved in
  this document's git history).
- Advertised-surface census at this commit: README.md carries no
  type-4/behavioural feature rows (the dead ToC entry and its
  docs/CLI.md anchor were dropped by engine-S31c);
  `docs/algorithms/clustering.md` documents only the wired passes
  (hash buckets, Jaccard, APTED with pre-filters, Containment
  fallback, union-find); every class under `src/Semantic/` and
  `src/Validation/` now states its wired/unwired status per the
  engine-S31a catalog ledger.
- Path forward for the planned tier: wiring `BehaviouralSimilarity`
  into the Clusterer was an explicit product call, and engine-S31a
  ledger row 3 required an opt-in gate for it. The call was made:
  the tier shipped on 2026-12-05 behind the `--scorer=behavioural`
  value of the existing scorer knob (root config key `scorer`) —
  not its own long option, as the dated amendment below records.
  In the interim, this ADR was the only tracked doc permitted to
  name the planned flag; no other tracked doc could name it.

## Amendment 2026-12-04 — LSH candidate tier wired (once-S163, owner ruling 2b)

On 2026-12-04, under owner ruling 2b, the opt-in `--lsh-tier` flag
(root config key `lsh_tier`) was shipped, wiring `LshIndex` (MinHash
banding) and `BloomCandidateIndex` into candidate generation as a
second pair door behind the n-gram inverted index — the scoring tiers
above are unchanged, `ExternalSort` stays unwired, and flag-off runs
produce a byte-identical candidate stream.

## Amendment 2026-12-05 — behavioural tier wired (once-S162, owner ruling 2026-12-03 arm b)

On 2026-12-05 the planned type-4 tier shipped as the
`--scorer=behavioural` opt-in (root config key `scorer` gains the
value; no new long option — the scorer knob is the flag family this
decision already owns). `BehaviouralSimilarity` and its injected
`ControlFlowGraph` shape band are now live on both scoring engines,
gated to armed runs; the `MatchTier` vocabulary gains `behavioural`;
the tier threshold is the internal constant
`Clusterer::DEFAULT_BEHAVIOURAL_THRESHOLD` (0.85); and the candidate
budget covers tier pairs by placement — pairs are counted at yield,
upstream of the arm (full law in Tier-3 fallbacks above). Default
runs never construct either class: unarmed output is byte-identical,
goldens hold.
