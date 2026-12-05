<?php
declare(strict_types=1);

namespace Phpdup\Semantic;

/**
 * No-op TypeProvider. Returns null for every query so callers fall
 * back to their own heuristics. Cost: zero — the call is monomorphic
 * and JIT-friendly.
 *
 * Status: WIRED (once-S187): this is the argument-free default of
 * {@see \Phpdup\Refactor\ParameterSynthesizer} — every pipeline run
 * without a staged analyser report queries this zero-cost no-op,
 * gets an abstention, and decides from its own heuristics.
 */
final class NullTypeProvider implements TypeProvider
{
    #[\Override]
    public function typeAt(string $file, int $line): ?string
    {
        return null;
    }

    #[\Override]
    public function name(): string
    {
        return 'null';
    }
}
