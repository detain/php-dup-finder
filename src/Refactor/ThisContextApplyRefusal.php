<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;

/**
 * O-05 (php-dup-finder-output-005) — the context leg of the free-variable
 * door: a hoisted artifact body that reads `$this` is refused, named and
 * loud, before a single byte is written.
 *
 * The defect this kills: the walk behind {@see FreeVariableApplyRefusal}
 * tolerated `$this` as a "context binding" handled beside its superglobal
 * roster — while {@see ApplyExtractor::buildFunctionFile()} emits the
 * artifact as a PLAIN namespace-level function. No object call binds
 * `$this` inside that function: `$this->prop` dereferences nothing, a bare
 * `$this` reads an undefined variable, and every rewritten call site
 * answers differently than the member did — lint-green the whole way,
 * because PHP shapes a missing `$this` as a warning-and-null or a late
 * Error, never as a compile failure. The tolerated-leg docblock claimed
 * the `$this` "rides the caller"; nothing in the emitted artifact ever
 * received it.
 *
 * This is the transactional sibling of {@see FreeVariableApplyRefusal} —
 * the twelfth member of the once-S47 {@see ApplyRefusal} family (O-07's
 * typed-slot door joined first in the same wave, so the belt census
 * numbers this leg twelve): it
 * speaks the shared '%s: refusing cluster %s — %s' skeleton and closes
 * with the tree-unchanged / no-files-written clause. The voice is
 * `this-context: $this` — the token the walk records SCOPE-FAITHFULLY:
 * a read refuses only where no enclosing frame binds an object. Frame
 * zero (the emitted namespace-level function) never does, and neither
 * does a closure or arrow declared straight inside the hoist — they
 * inherit the artifact's objectless context and refuse. A nested
 * class's OWN method is lawful scope: the class expression rides the
 * hoist and its methods execute unchanged (anonymous classes
 * included), and closures inside such a method keep that method's
 * `$this` exactly the way PHP hands it down. When a body carries the
 * unbound context leg AND ordinary free reads, the context voice leads
 * — the object the hoist can never receive dominates the locals a
 * future promotion might (the precedence is pinned at the door and
 * belted here).
 *
 * What stays OUTSIDE this door: the static legs of the non-revert census
 * — static-property fetches, class constants and global function names
 * are plain `Node\Name` shapes the walk never resolves, and the
 * `self::`/`static::`/`parent::` screen remains
 * {@see \Phpdup\Reporting\RefactorPatchReporter}'s UNSAFE business,
 * untouched. Method/trait-context EMISSION (landing the body as a method
 * that keeps the object) is explicitly OUT of scope for extraction in v1
 * — this door refuses; it does not fix.
 */
final class ThisContextApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        'a hoisted artifact body that reads $this, which the emitted namespace-level function can never bind';

    /**
     * The bare verdict: the door does not enumerate `$this` occurrences —
     * one context breach refuses the whole cluster, named by the
     * generated function the body was headed for.
     */
    public static function forBody(Cluster $cluster, string $funcName): self
    {
        return new self(self::refusingCluster(
            self::CORE,
            $cluster->id,
            sprintf(
                'this-context: $this — the generated function %s() is emitted as a plain namespace-level function, '
                . 'and PHP binds $this only in a method-call context; the hoisted body reads the object its members '
                . 'were invoked on, so the applied artifact would dereference nothing at runtime. Emitting the '
                . 'artifact in method or trait context is out of scope for extraction in v1 — the shared code stays '
                . 'in the class. The tree is unchanged; no files were written.',
                $funcName,
            ),
        ));
    }
}
