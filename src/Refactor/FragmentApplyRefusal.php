<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Extraction\BlockExtractor;

/**
 * Item 2.1 — the 'fragment' kind apply-refusal (typed, loud, never silent),
 * the statement-run sibling of {@see ScriptKindApplyRefusal} and
 * {@see WindowApplyRefusal}.
 *
 * A 'fragment' block is a SYNTHETIC cut: a contiguous run of statements
 * from a shared-miner statement list (function/method/closure body or a
 * top-level fold), wrapped in a Stmt\Block we minted. It may even span
 * declaration boundaries once stitched, and:
 *
 *   - BlockAstLoader canNOT relocate a fragment — no parse-tree position
 *     corresponds to the wrapper (the same silent-mis-anchor class the
 *     script/window refusals guard);
 *   - apply/patch extraction and member call-site rewriting therefore
 *     refuse fragment clusters in v1: a statement-run cut is a detection
 *     device for cross-boundary clones, not an extractable abstraction.
 *
 * Signature building is deliberately NOT refused — the 1.3/1.2 posture:
 * the signature is the evidence, the refusal guards AST-addressing
 * actions.
 *
 * Under the exit contract (docs/CLI.md), a runtime refusal is exit 1 —
 * Command::dispatch() catches it by type and prints the `phpdup:` line.
 *
 * once-S47 (php-dup-finder-once-114): templates folded into
 * {@see ApplyRefusal}; messages byte-identical to the per-file copies.
 */
final class FragmentApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        "'fragment'-kind blocks are synthetic statement runs from the shared miner (item 2.1): they have no "
        . 'parse-tree position a relocation pass could anchor to and their boundaries are not extractable '
        . 'units, so AST-addressing operations on them are refused in v1';

    protected const KIND = BlockExtractor::FRAGMENT_KIND;

    protected const BLOCK_SUFFIX = '. Fragments keep their extracted AST instead of being relocated; name '
        . '--kinds fragment to mint them, and read their clusters as evidence — extraction is refused in v1.';
}
