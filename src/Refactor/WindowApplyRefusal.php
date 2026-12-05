<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Extraction\BlockExtractor;

/**
 * Item 1.2 — the 'window' kind apply-refusal (typed, loud, never silent),
 * the scan-window sibling of {@see ScriptKindApplyRefusal}.
 *
 * A 'window' block is a SYNTHETIC cut: a run of statements sliced out of
 * an oversized body and wrapped in a Stmt\Block we minted (WindowPacker).
 * Same law as the 1.3 folds, same consequences:
 *
 *   - BlockAstLoader canNOT relocate a window — no parse-tree position
 *     corresponds to the wrapper (silent-mis-anchor class: forbidden);
 *   - apply/patch extraction and member call-site rewriting therefore
 *     refuse window clusters in v1: the window boundary is not a source-
 *     contiguous refactorable unit, and a hole-free signature over a
 *     fragment cut mid-body is a description, not an extractable
 *     abstraction.
 *
 * Signature building is deliberately NOT refused — exactly the script
 * posture (item 1.3 detection-only): the signature is the evidence the
 * operator reads, the refusal guards the AST-addressing actions.
 *
 * Under the exit contract (docs/CLI.md), a runtime refusal is exit 1 —
 * Command::dispatch() catches it by type and prints the friendly
 * `phpdup:` line, mirroring the ScriptKindApplyRefusal precedent.
 *
 * once-S47 (php-dup-finder-once-114): templates folded into
 * {@see ApplyRefusal}; messages byte-identical to the per-file copies.
 */
final class WindowApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        "'window'-kind blocks are synthetic statement cuts from oversized bodies (item 1.2): they have no "
        . 'parse-tree position a relocation pass could anchor to and their boundaries are not extractable '
        . 'units, so AST-addressing operations on them are refused in v1';

    protected const KIND = BlockExtractor::WINDOW_KIND;

    protected const BLOCK_SUFFIX = '. Windows keep their extracted AST instead of being relocated; lower '
        . 'max_block_size (or raise it toward the cost ceiling you accept) to make the parent body itself comparable.';
}
