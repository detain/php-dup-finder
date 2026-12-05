<?php
declare(strict_types=1);

namespace Phpdup\Text;

/**
 * Item 7.1: one tokenized non-PHP file — the harvester's unit of work.
 *
 * roster-S60 (fixes roster-067): the file stream carries the two
 * projections the window matcher consumes — the blanked alphabet stream
 * and the 1-based start line per token — and nothing else. The list of
 * 6-field {@see TextToken} objects that {@see TextTokenizer::tokenize()}
 * mints is projected here in ONE constructor walk and dies at this door:
 * single-char punctuation is the majority token on minified/JSON input
 * and needs no resident object (the corpus resident surface shrinks from
 * ~200 B/token toward the consumed-token floor — the finding's 81×
 * amplification, which the old lazy-but-RETAINED list paid for every
 * admitted file at once).
 *
 * Consumer census at tip (why dropping the objects is safe, and why the
 * projections are byte-identical to the old lazy walk):
 *  - windows: NgramFingerprint::windows() reads {@see blanked()} only;
 *  - harvest: {@see TextRunHarvester} reads blanked(), {@see lines()}
 *    (emit/ranges) and file/profile identity — never token objects;
 *  - block factory: {@see TextRun::blankedTokens()} slices the blanked
 *    stream — the fold and pair outputs see the same strings, in the
 *    same order, from the same mints.
 * Nothing in src/ or tests/ read the retired public $tokens property.
 * The mint-time contract (tokenize() returning the full object list, and
 * the tokenizer's own previous-token law reading it) is untouched — only
 * the RESIDENT shape changed, so every stream, fold and hash is
 * byte-identical, which tests/Unit/Text/TextTokenizerStreamsTest pins.
 */
final class TextFileTokens
{
    /**
     * @param list<TextToken> $tokens tokens in source order, as minted by
     *                                {@see TextTokenizer::tokenize()} —
     *                                projected here, never retained
     */
    public function __construct(
        public readonly string $file,
        public readonly LangProfile $profile,
        array $tokens,
    ) {
        $blanked = [];
        $lines   = [];
        foreach ($tokens as $t) {
            $blanked[] = $t->blanked;
            $lines[]   = $t->line;
        }

        // The stream is position-indexed (window offsets ARE token
        // offsets), so the harvest seeds, the seen-anchor walk, the
        // content-stable ranks and the run ranges read exactly what the
        // old lazy projections produced, entry for entry.
        $this->blankedStream = $blanked;
        $this->tokenLines    = $lines;
    }

    /** @var list<string> blanked alphabet stream (minted at construction) */
    private array $blankedStream;

    /** @var list<int> start line per token, parallel to the stream */
    private array $tokenLines;

    /**
     * @return list<string> the blanked token stream (tier comparison alphabet)
     */
    public function blanked(): array
    {
        return $this->blankedStream;
    }

    /**
     * @return list<int> 1-based line of each token, parallel to {@see blanked()}
     */
    public function lines(): array
    {
        return $this->tokenLines;
    }

    public function size(): int
    {
        return count($this->blankedStream);
    }
}
