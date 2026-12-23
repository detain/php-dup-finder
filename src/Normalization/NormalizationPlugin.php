<?php
declare(strict_types=1);

namespace Phpdup\Normalization;

use PhpParser\Node;

/**
 * Hook for user-defined canonicalisation passes.
 *
 * Implementations are loaded from {@see ConfigLoader} via the
 * `normalization.plugins` array in `phpdup.json`. Each plugin is
 * called once per node during normalisation — in EVERY mode — after
 * that mode's built-in passes have run on the node: `strict` has
 * only the identifier pass behind it, `default` adds literal and
 * named-argument canonicalisation, and `aggressive` also adds the
 * name and attribute passes. (The match/switch fold replaces nodes
 * in a later leave pass, so plugins see the original Match_/Switch_
 * shape, never the synthetic `__MATCH__` call.) Mutations to $node
 * are picked up by the surrounding NodeTraverser.
 *
 * php-dup-finder-once-029: this invocation used to sit behind the
 * strict/default early-returns, so plugins written to this contract
 * silently never ran outside aggressive mode. The loop relocated and
 * this docblock now states what actually happens.
 *
 * $mode names the canonicalisation set that produced the node as
 * handed to you — one of strict/default/aggressive. Plugins should
 * self-gate to the modes where their rewrites make sense.
 *
 * php-dup-finder-once-140 (once-S69): throwing is contained, never
 * fatal. Each visit() runs inside a per-plugin try/catch — a plugin
 * that throws is skipped for the remainder of that normalize() call
 * (every call re-arms it), its surviving colleagues keep running, and
 * one skip-note naming the plugin and the reason rides the run's
 * scan_notes carrier. A run degraded this way completes with exit 0
 * and its notes; determinism is preserved because the containment is
 * identical on the worker mint leg and the lazy AST-reload leg.
 *
 * php-dup-finder-once-178: instances are per-leg. The worker mint leg
 * and the lazy AST-reload leg each construct their own PluginRegistry,
 * so a plugin is instantiated per leg and must not carry state across
 * visits. A stateful plugin degrades different blocks on the two legs;
 * that divergence surfaces as a reload-hash refusal (the member is
 * excluded from the refactor leg), never as a plugin-specific note.
 */
interface NormalizationPlugin
{
    public function visit(Node $node, string $mode): void;
}
