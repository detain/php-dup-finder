<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

/**
 * One scope frame of the output-S03 free-variable walk (the door inside
 * {@see ApplyExtractor::planRewrites()}).
 *
 * Mutable accumulator by design — the walk adds binds/reads in place as it
 * descends, and the frame stack keeps ONE type at every depth (the shape
 * the phpstan by-ref analysis demands). `bubbles` carries PHP's own rule:
 * an arrow function resolves its unbound names in the enclosing scope, so
 * its leftover reads move up instead of being freed; closures and named
 * functions/methods seal.
 *
 * `classScoped` (O-05) carries the same PHP-faithful rule for the context
 * leg: a frame whose declarations bind an object — a (possibly anonymous)
 * class's ClassMethod, or a closure/arrow nested inside such a scope,
 * which inherit the enclosing frame's flag exactly the way PHP's `$this`
 * does. A named Function_ frame clears it (a named function never receives
 * `$this`), and frame zero always starts cleared: the artifact the door
 * guards is a namespace-level function. A `$this` read is lawful only
 * inside a classScoped frame; everywhere else it records the refusal
 * token.
 */
final class ArtifactFrame
{
    /**
     * @param array<string, true> $binds names this frame's grammar declares
     * @param array<string, true> $reads names this frame's body reads
     */
    public function __construct(
        public array $binds = [],
        public array $reads = [],
        public bool $bubbles = false,
        public bool $classScoped = false,
    ) {
    }
}
