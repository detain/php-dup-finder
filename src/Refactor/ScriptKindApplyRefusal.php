<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

/**
 * Item 1.3 — the 'script' kind apply-refusal (typed, loud, never silent).
 *
 * A 'script' block is a SYNTHETIC fold: its AST is a Stmt\Block wrapper we
 * minted around a run of top-level statements, not a node the parser put
 * into the file's tree. Consequence, codified as law:
 *
 *   - BlockAstLoader canNOT relocate a synthetic block — there is no
 *     parse-tree position that corresponds to the wrapper, so the P4
 *     relocation machinery would be reaching for a node that never
 *     existed (silent-mis-anchor class: forbidden);
 *   - therefore --apply / RefactorPatchReporter extraction + member call
 *     site rewriting CANNOT address script clusters in v1: there are no
 *     call sites, and the fold boundaries are not source-contiguous.
 *
 * Every such surface refuses with this exception, naming the kind and the
 * limitation. Under the exit contract (docs/CLI.md), a runtime refusal is
 * exit 1 — Command::dispatch() catches it by type and prints the friendly
 * `phpdup:` line, mirroring the CandidateBudgetException precedent.
 *
 * once-S47 (php-dup-finder-once-114): the door THIS class lived behind was
 * the finding's drift specimen — the member test read the RAW LITERAL
 * 'script' while its five siblings read BlockExtractor constants. The
 * templates now ride {@see ApplyRefusal}; the species name is bound once,
 * at {@see ApplyRefusal::SCRIPT_KIND}, which the family belt pins to the
 * ALL_KINDS membership. The minted messages are byte-identical to the
 * per-file copies they replace.
 */
final class ScriptKindApplyRefusal extends ApplyRefusal
{
    protected const CORE =
        "'script'-kind blocks are synthetic top-level folds (item 1.3): they have no parse-tree "
        . 'position a relocation pass could anchor to and no member call sites to rewrite, so '
        . 'AST-addressing operations on them are refused in v1';

    /** No BlockExtractor constant exists for this species — the drift's root; bound to the family now. */
    protected const KIND = self::SCRIPT_KIND;

    protected const BLOCK_SUFFIX = '. Run with lazy_ast=false (or --no-lazy-ast) so script blocks '
        . 'keep their extracted AST instead of being relocated.';
}
