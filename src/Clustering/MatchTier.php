<?php
declare(strict_types=1);

namespace Phpdup\Clustering;

/**
 * The similarity tier used to match a pair of blocks.
 *
 * When a pair first passes a scoring phase, it is tagged with that
 * tier. If a later phase improves the score the tier is NOT updated
 * ("first wins" policy) — this preserves which detection mechanism
 * originally found the match. engine-S12 (php-dup-finder-engine-014)
 * enforces the law at the writers: the candidate stream's dedup set is
 * permanent (a pair key is enumerated at most once), and the Clusterer
 * edge-map writer keeps the first-arrival edge, so the reported
 * match_tier/similarity evidence is the first lane's verdict — never
 * whatever weaker lane re-encountered the pair last.
 *
 * engine-S15 (php-dup-finder-engine-056 item 1, product story): the
 * case `Ted = 'ted'` was DELETED here. No scoring arm could ever have
 * minted it: candidate generation is bag-driven (the n-gram inverted
 * index proposes pairs, the Jaccard gate admits them) and APTED/TED
 * only ever REFINES pairs Jaccard already found — under first-wins
 * semantics such a pair keeps its 'jaccard' tier, with the TED verdict
 * carried in the edge weight itself (min(jac, ted)). A "tree-edit
 * tier" pair — a match TED originated — is unreachable by this
 * architecture, so the enum promised a tier the detector structurally
 * cannot report. The vocabulary is now exactly the set of tiers the
 * engines emit; the honesty invariant is pinned in tests
 * (TedSizeGateTest::testTierVocabularyMintsNoPhantomTier).
 *
 * Follow-on CLOSED (shell-S46): the stranded fork-side twin
 * PairScoreWorker::TIER_TED has been dropped. The worker's TIER_*
 * constants and this enum are now pinned equal as SETS by
 * tests/Unit/Parallel/PairScoreWorkerTierBeltTest.php, and every tier
 * the worker emits funnels through MatchTier::from() at its emit seam,
 * so a tier outside this vocabulary fails loud at production time.
 */
enum MatchTier: string
{
    case ExactHash = 'exact-hash';
    case Jaccard = 'jaccard';
    // Item 1.2: the pair passed the jaccard tier but its LARGER MEMBER
    // exceeds max_ted_size — the gate compares max($a->size, $b->size),
    // not the combined size, in both scoring arms
    // (Clusterer::scorePairsSerially() serial loop and
    // PairScoreWorker::score() fork twin) — so APTED/TED never judged
    // it; the match is bag-similarity only and is labelled as
    // structurally UNVERIFIED.
    // Mirrored byte-for-byte by PairScoreWorker::TIER_JACCARD_UNVERIFIED
    // (dual-vocabulary drift trap — pinned by equality in tests).
    case JaccardUnverified = 'jaccard-unverified';
    case Containment = 'containment';
    case Ir = 'ir';
    case Ml = 'ml';
    // Tier-4 opt-in (once-S162, owner ruling 2026-12-03 arm b): the pair
    // was admitted by BehaviouralSimilarity's dataflow/DB/CFG overlap on a
    // `--scorer=behavioural` run. Emitted by BOTH engines —
    // Clusterer::scorePairsSerially() and PairScoreWorker::score() — and
    // mirrored by PairScoreWorker::TIER_BEHAVIOURAL (dual-vocabulary drift
    // trap — pinned by equality in the tier belt test).
    case Behavioural = 'behavioural';
}
