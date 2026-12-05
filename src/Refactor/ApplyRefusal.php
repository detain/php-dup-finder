<?php
declare(strict_types=1);

namespace Phpdup\Refactor;

use Phpdup\Clustering\Cluster;
use Phpdup\Extraction\Block;

/**
 * once-S47 (php-dup-finder-once-114) — the single base of the typed
 * apply-refusal family.
 *
 * The finding named six near-identical *ApplyRefusal classes
 * (script/class/window/fragment/html_script/text): two sprintf templates,
 * one member-count loop and one doctrine constant repeated across six
 * files — and already drifted: the script leg compared the RAW LITERAL
 * 'script' while every other leg read its BlockExtractor::X_KIND constant
 * ('script' is in ALL_KINDS but carries no constant of its own, so
 * {@see self::SCRIPT_KIND} here is its new home; the family belt pins the
 * literal equality AND the ALL_KINDS membership, so neither side can move
 * silently). The six now carry data only — their CORE doctrine prose,
 * their KIND word, their forBlock verb and their advice sentence — and
 * the templates below mint every message byte-identically to the
 * per-file copies they replaced. The pins are the proof: the
 * expectExceptionMessage/assertStringContainsString arms across the
 * tests/Unit/Refactor/, Extraction/, Cli/ and Watch/ families and the
 * Integration apply/loader legs stayed green UNCHANGED; any moved
 * expectation would be a behavior drift and a loud disclosure, not a
 * silent re-pin (once-064's hardening shape: fold + belt, zero moved
 * goldens).
 *
 * The refusal grammar is single-sourced against the family (the law the
 * once-S67 review armed when it minted the SIGINT sibling), not forked:
 * this base does NOT invent a new message shape. The carrier-root stays
 * \RuntimeException, so every existing catch surface — Command's typed-
 * halt arm, WatchRunner::runGuarded(), the reporter's per-cluster
 * `Skipped:` spine — keeps working by type exactly as before. The two
 * transactional siblings (OptionalBlockApplyRefusal,
 * InterruptedApplyRefusal) join the family for identity and mint their
 * pre-window sentence through {@see self::refusingCluster()} — the one
 * shared '%s: refusing cluster %s — %s' skeleton they already spoke in
 * common. ApplyExtractor's inline generic refusals are NOT folded here:
 * they are the extractor's own voice, outside this step's finding.
 *
 * The output group's once-004 note proposed a future
 * RegionKindApplyRefusal "beside the existing class-kind family" — under
 * this base such a class is one data block: CORE, KIND, BLOCK_SUFFIX.
 *
 * @phpstan-consistent-constructor — every member inherits RuntimeException's
 * constructor untouched, so `new static()` in the templates below is safe
 * from any called class.
 *
 * @psalm-consistent-constructor (the same law in psalm's spelling)
 */
abstract class ApplyRefusal extends \RuntimeException
{
    /**
     * The 'script' kind word — the species BlockExtractor mints into
     * {@see \Phpdup\Extraction\BlockExtractor::ALL_KINDS} without owning a
     * constant for it. Every read of the species name in this namespace
     * (the ScriptKind door and ApplyExtractor's apply() entry guard) binds
     * here, which is what ends the raw-literal drift once-114 counted.
     */
    public const SCRIPT_KIND = 'script';

    /**
     * Message-lead doctrine prose. The defaults below are never emitted —
     * every surface that mints a message through the templates is a kind
     * class, and each overrides all four (the family belt enumerates them).
     */
    protected const CORE = 'ApplyRefusal';

    /** The species word interpolated into both sentences ('window', …). */
    protected const KIND = self::SCRIPT_KIND;

    /** The forBlock verb: 'load' for the relocation doors the loader calls. */
    protected const BLOCK_VERB = 'load';

    /** The sentence appended verbatim after the '(range)' paren. */
    protected const BLOCK_SUFFIX = '';

    /**
     * The apply/dry-run patch surfaces: refuse per cluster before any work
     * happens, counting this species' members — the six files' identical
     * loop and sentence, once.
     */
    final public static function forCluster(Cluster $cluster, string $surface): static
    {
        $kind  = static::KIND;
        $count = 0;
        foreach ($cluster->members as $member) {
            if ($member->kind === $kind) {
                ++$count;
            }
        }
        return new static(sprintf(
            '%s: %s refused cluster %s, which carries %d %s-kind member(s).',
            static::CORE,
            $surface,
            $cluster->id,
            $count,
            $kind,
        ));
    }

    /**
     * The BlockAstLoader relocation surface: refuse per block, loudly.
     * (ClassKindApplyRefusal keeps this anatomy for shape parity while
     * deliberately never calling it — a class RELOCATES; see its docblock.)
     */
    final public static function forBlock(Block $block, string $surface): static
    {
        return new static(sprintf(
            '%s: %s was asked to %s the %s block %s in %s (%s)',
            static::CORE,
            $surface,
            static::BLOCK_VERB,
            static::KIND,
            $block->qualifiedName(),
            $block->file,
            (string) $block->range,
        ) . static::BLOCK_SUFFIX);
    }

    /**
     * The pre-window transaction sentence the two ledger doors share:
     * '<door>: refusing cluster <id> — <cause>'. Byte-identical to the
     * sentences both files minted by hand before the fold.
     */
    protected static function refusingCluster(string $door, string $clusterId, string $cause): string
    {
        return sprintf('%s: refusing cluster %s — %s', $door, $clusterId, $cause);
    }
}
