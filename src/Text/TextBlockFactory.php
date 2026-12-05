<?php
declare(strict_types=1);

namespace Phpdup\Text;

use PhpParser\Node;
use Phpdup\Extraction\Block;
use Phpdup\Extraction\BlockExtractor;
use Phpdup\Fingerprint\NgramFingerprint;
use Phpdup\Fingerprint\SubtreeHasher;
use Phpdup\Util\ControlText;
use Phpdup\Util\LineRange;

/**
 * Item 7.1: turns a harvested run into a kind-'text' Block.
 *
 * The fold carrier is the T1a-proven raw-text identity channel: a
 * synthetic {@see Node\Stmt\InlineHTML} whose value is the run's blanked
 * tokens joined by single spaces. AstSerializer rides free text verbatim
 * into the frame (stringifyScalar), so the fold is deterministic, carries
 * no original whitespace, and gives every machine its expected behavior
 * for free:
 *
 *  - SubtreeHasher folds equal blanked streams (modulo original layout —
 *    type-2 by construction) to one structuralHash, so true twins fuse in
 *    the Clusterer's phase-1 exact buckets WITHOUT any tier-specific
 *    clustering leg (one-formula law; the Clusterer never learns this
 *    exists);
 *  - NgramFingerprint::fingerprintTokens() bags the run through the very
 *    same roll-window + master-dictionary path the AST bags use — the
 *    near-duplicate tier sees the same alphabet;
 *  - the fold string is the blanked stream: literals blank to 'S', so
 *    their bytes never cross this door, and identifiers/numbers never
 *    ride it either (the 'I'/'N' projection);
 *  - since roster-063 the tokenizer door mints the stream CONTROL-FREE
 *    and VALID-UTF-8 (see the fold doctrine in {@see TextTokenizer}):
 *    C0/DEL/C1 and malformed bytes erase at mint to the shared U+FFFD
 *    marker, and a multi-byte character can no longer be split into
 *    invalid halves;
 *  - roster-S61 extends the same erase-at-mint posture to THIS door:
 *    the run's blanked stream passes through
 *    {@see \Phpdup\Util\ControlText::substitute()} (the venue's
 *    FORGE_BYTES arm — NUL/LF/CR/ESC) before the fold joins and before
 *    the bag and hash read it, so a directly-injected {@see TextFileTokens}
 *    stream cannot forge the Block's representation even if the
 *    tokenizer gate were bypassed or regressed. The arm's vocabulary is
 *    exactly the venue's four forge bytes: BEL stays a tokenizer
 *    byte-class-gate case and the invisible-format Cf class (U+202E
 *    included) stays once-144's display-arm jurisdiction — this door
 *    invents no second scrub;
 *  - the scope of that promise is the Block's OWN fold representation
 *    (canonical/ast value, structuralHash, ngramBag). The report
 *    payload's member TEXT is a different channel: the excerpt and
 *    source/evidence surfaces RE-READ THE FILE FROM DISK
 *    (HtmlReporter::loadSources → SourceTextStore::lines, keyed on
 *    file + range alone), so raw bytes planted in scanned sources reach
 *    those artifacts through the SINK, and no mint-side scrub can cure
 *    them — that substitution leg is the once-127 sink family's own
 *    step, not a claim this door can honestly make. $block->file stays
 *    raw by design: the disk re-readers key on the real path;
 *  - roster-S62 (fixes roster-064) scrubs the basename NAME arm at this
 *    door: {@see \Phpdup\Util\ControlText::substitute()} wraps the
 *    basename — the SAME venue arm S61 rides (FORGE_BYTES → U+FFFD, no
 *    invented vocabulary; clean, é/CJK and marker-form basenames ride
 *    byte-identical, so the minted name is a pure function of the run,
 *    never the raw path). POSTURE, chosen over the `text-run-N`
 *    placeholder alternative: substitute PRESERVES identity — the
 *    scrubbed basename still names the run for PlacementAdvisor, the
 *    TUI panel, the report labels and SignatureBuilder's name leg —
 *    where a placeholder erases it and would force a mint counter into
 *    this stateless factory. The name is the tree's public data and
 *    obeys the FORGE_BYTES doctrine AT SOURCE; the consumer scrubs
 *    (ViewState's display arm, CliReporter's label scrub) STAY as
 *    second layers — defense in depth, never weakened. One honest
 *    consequence: U+FFFD is a legal PHP label byte, so a substituted
 *    suggestion (e.g. `notify<U+FFFD>`) can survive the output-S23
 *    compilability guard and PRINT the marker where the raw ESC form
 *    collapsed the suggestion to `extractedFunction` — a visible
 *    substitution instead of silent identity loss is the point.
 *
 * roster-S64 (fixes roster-033; OWNER ruling 2026-12-03, arm (a)): the
 * tier's secret-material posture is full DISCLOSURE — raw-but-disclosed,
 * never redacted. The admitted classes are secret-dense by nature (deploy
 * YAML, shell scripts, templates, configs, browser bundles):
 *  - admit-roster: js mjs cjs jsx ts tsx json tpl twig yaml yml sh bash zsh css scss html
 * The roster IS {@see LangProfiles::extensions()} — the belt
 * tests/Unit/Text/TextDisclosurePostureTest pins this line, the README
 * entry and the docs/CLI.md text-kind entry against it, so prose cannot
 * rot behind the table. Blanking governs MATCHING only: the fold carries
 * the 'S'/'I'/'N' projection, but every surface that embeds member TEXT
 * (HtmlReporter's source panes via loadSources → SourceTextStore, the
 * JSON source/evidence payload, DiffReporter, EvidencePackBuilder,
 * AuditMdReporter) re-reads the file from disk and publishes its
 * ORIGINAL bytes — a password planted in a scanned .yaml appears
 * verbatim in the artifact, exactly as ruled. The publishers that carry
 * no member bytes still disclose identity raw: SarifReporter and
 * GitLabSastReporter emit the member's file path verbatim (SARIF as its
 * percent-encoded URI form) plus line coordinates, with no source text
 * embedded — verified at this tip, and an arm that ever starts embedding
 * evidence would ride this same posture. No Codacy emitter ships in this
 * tree. The scrubbed doors (S61/S62 mint arms, AuditMd's inline/code
 * venues) substitute the stream-forging control class only — the
 * FORGE_BYTES roster (NUL/LF/CR/ESC, {@see ControlText::substitute()}) —
 * and never touch secrets: other control bytes in a minted name ride
 * raw (a BEL in a filename survives the name mint), and the fold stream
 * earns its control-free status from the tokenizer gate (C0/DEL/C1
 * erasure), not from the mint substitute; the displayable() venue is
 * the CLI display arm, not an artifact door. The ruling's second half
 * was this mint scrub, delivered there, and the sink caveat in the
 * bullet above stays the honest scope — no artifact byte is promised
 * control-free beyond those doors. The redaction-knob arm was NOT ruled: there is no key,
 * flag or substitution of secret bytes at any door, and if the owner
 * ever rules redaction semantics it changes report payloads (breaking-
 * ish for artifact consumers) and must re-open this contract. Practical
 * consequence for users: a report written over a secret-dense tree
 * contains those secrets — ship and store it like the sources it quotes.
 *
 * $size is the token count — the tier's honest stand-in for node count
 * (the doc's 'size = token count proxy'); impact stays line-based via
 * $range (E3 machinery, no Ranker change needed or allowed).
 */
final class TextBlockFactory
{
    public function __construct(
        private readonly NgramFingerprint $fingerprinter,
        private readonly SubtreeHasher $hasher,
    ) {
    }

    public function fromRun(TextRun $run): Block
    {
        // roster-S61 mint scrub: the fold, its hash and its bag are all
        // derived from ONE ControlText-aligned stream, so a directly
        // injected run cannot forge the Block representation. For
        // tokenizer-minted streams this call is byte-identical to the
        // old pass-through — the roster-063 gate already erased every
        // forge byte (substitute leaves clean text alone).
        // roster-S62 extends the same door to the NAME arm: the minted
        // member name is substitute(basename(...)) — posture reasoned in
        // the class docblock; $block->file stays raw for the disk
        // re-readers.
        $blanked = array_map(
            static fn(string $token): string => ControlText::substitute($token),
            $run->blankedTokens(),
        );
        $fold    = implode(' ', $blanked);
        $node    = new Node\Stmt\InlineHTML($fold);

        $block = new Block(
            file: $run->file(),
            range: new LineRange($run->startLine, $run->endLine),
            kind: BlockExtractor::TEXT_KIND,
            namespace: null,
            class: null,
            name: ControlText::substitute(basename($run->file())),
            ast: $node,
        );
        $block->canonical      = $node;
        $block->structuralHash = $this->hasher->hash($node);
        $block->ngramBag       = $this->fingerprinter->fingerprintTokens($blanked);
        $block->size           = count($blanked);

        return $block;
    }
}
