<?php
declare(strict_types=1);

namespace Phpdup\Ml;

use Phpdup\Extraction\Block;

/**
 * Capability extension of {@see PairScorer}: a scorer that can answer a
 * WHOLE chunk of pairs in one call.
 *
 * engine-S05 (php-dup-finder-engine-004): the serial pair-scoring lane
 * ({@see \Phpdup\Clustering\Clusterer::scorePairsSerially()}) used to dial
 * {@see PairScorer::score()} once per ML-fallthrough pair — one synchronous
 * round-trip per pair, while the fork lane
 * ({@see \Phpdup\Parallel\PairScoreWorker::score()}) had amortized the same
 * candidates into one {@see self::scoreBatch()} call per window. The serial
 * engine now buffers fallthrough pairs and flushes batch-sized chunks the
 * same way; this interface is the capability it probes: a scorer that
 * implements it gets the batched lane, a scorer that does not (an older
 * transport, a bare test double) keeps the per-pair {@see PairScorer::score()}
 * degradation lane, which stays a first-class contract of the base interface.
 *
 * A probe, not a marker: the Clusterer dispatches on `instanceof` here
 * rather than a method_exists walk so the batched call site is type-checked
 * by phpstan/psalm like every other call in the cascade.
 */
interface BatchPairScorer extends PairScorer
{
    /**
     * Score many `(A, B)` block pairs in one logical operation.
     *
     * The wire contract is the one {@see MlPairClient::scoreBatch()}
     * documents and pins: the verdict list is positionally aligned with
     * `$pairs` (entry i answers pair i, a whole response of the wrong
     * arity is voided to null), and a per-entry null degrades only that
     * pair. Null is returned when the batch itself failed (transport
     * error, malformed response, degraded mode) — the caller then owns
     * the retry/degradation decision (the fork worker backs off on 429
     * via once-S45; the serial engine falls back to per-pair scoring).
     *
     * @param list<array{0: Block, 1: Block}> $pairs
     * @return list<array{similarity: float, confidence: float}|null>|null
     *         Null when the batch as a whole produced no verdicts.
     */
    public function scoreBatch(array $pairs): ?array;
}
