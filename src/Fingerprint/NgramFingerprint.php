<?php
declare(strict_types=1);

namespace Phpdup\Fingerprint;

use PhpParser\Node;
use Phpdup\Util\AstSerializer;
use Phpdup\Util\Delimiters;
use Phpdup\Util\IdentifierIds;

/**
 * Produces a multiset of canonical-token n-grams for a block.
 *
 * The multiset is what JaccardSimilarity compares. We use n=5 by
 * default — small enough to capture short patterns, large enough to
 * suppress trivial overlap. A bag-of-ngrams representation tolerates
 * minor reorderings (which exact-hash bucketing would not catch).
 *
 * Every bagged gram passes through the instance's master gram
 * dictionary (php-dup-finder-engine-011, engine-S18 half B): the
 * dictionary holds one canonical key string per distinct digest, so a
 * gram seen in a thousand blocks allocates one zend_string instead of
 * a thousand. Before this the dominant residency cost of a large
 * preprocess run was exactly that per-incidence string — the finding's
 * "every gram a separate 16-char hex zend_string" measurement — and
 * the bags (and everything keyed off them: the inverted index, the
 * serialized Blocks) now share the canonical object instead. Keys
 * carry identical content, insertion order and numeric-string
 * coercion as before, so bag bytes, candidate streams and persisted
 * blobs are unchanged; the int-keyed compact bag under --low-memory
 * keeps its masked-positive 63-bit keyspace (engine-042) untouched.
 *
 * The gram loop is a roll-window over one joined stream, and the stream
 * itself is shared with SubtreeHasher rather than re-walked — both legs
 * of php-dup-finder-engine-034, landed value-preserving in engine-S33;
 * see windows() for the byte-algebra argument and the handoff law
 * (item 7.1 hoisted the roll mint out of fingerprint() verbatim).
 *
 * Since engine-S28 (php-dup-finder-engine-030) the stamp fold and the
 * mode-gated strip run AS THE ROLLING PASS READS tokens — one closure,
 * one pass from the raw stream to the gram digests. Before the fusion
 * fingerprint() copied the whole stream once for foldStamps and a
 * second time for strip (two full array allocations per block) before
 * the join; the element-wise composition strip(fold(t)) is unchanged,
 * only the intermediate arrays are gone.
 */
final class NgramFingerprint
{
    /**
     * Gram width. Declared (not promoted) so the type can carry the
     * constructor's own floor: every window arithmetic indexes with
     * `$i + $n`, and only a proven non-negative offset is a legal list
     * index.
     *
     * @var int<2, max>
     */
    private readonly int $n;

    /**
     * Per-element fold applied by the rolling pass as it reads tokens
     * (engine-S28 fold-on-read). Built once at construction from the
     * mode: the stamp fold runs in BOTH numbering modes (Engine-S02a —
     * a name stamp carries identifier identity, not tier information);
     * the counter strip is the mode-gated item-1.1 knob. The
     * unnumbered closure composes them in exactly the sequence the two
     * standalone array_map lanes used to run: strip(fold(t)).
     *
     * @var \Closure(string): string
     */
    private readonly \Closure $tokenFold;

    public function __construct(
        int $n = 5,
        private readonly bool $lowMemory = false,
        // Item 1.1 (§5a): drop the `__V1`/`__CALL5`-style first-occurrence
        // counters from tokens before bagging. MUST be flipped in lockstep
        // with AptedDistance's label mode (shared IdentifierIds helper);
        // the mode also rides the `$toolFor` key in `PreprocessWorker::processStream()` (src/Parallel/PreprocessWorker.php:233), the
        // IndexStore config key and the ClusterCache config key, so a
        // cross-mode cache misfeed is impossible. false = byte-identical
        // legacy behaviour.
        private readonly bool $unnumbered = false,
    ) {
        if ($n < 2) {
            throw new \InvalidArgumentException('n must be >= 2');
        }
        $this->n = $n;
        $this->tokenFold = $unnumbered
            ? static fn(string $token): string => IdentifierIds::strip(IdentifierIds::foldStamps($token))
            : static fn(string $token): string => IdentifierIds::foldStamps($token);
    }

    /**
     * Master gram dictionary: digest key → the first-inserted canonical
     * key string. Bag and seed insertion always run through intern(),
     * so every occurrence of a repeated gram shares this one zend_string
     * (engine-011 residency; see class docblock, and roster-S51 for the
     * token-tier harvest riding the same door).
     *
     * @var array<string,string>
     */
    private array $gramDictionary = [];

    /**
     * Stable-id projection over the dictionary — the gram-side mirror
     * of engine-S18a's internId seam: one gram digest keeps the same
     * small non-negative int for the lifetime of this fingerprinter
     * (assigned lazily in first-interned order), and gramForKey()
     * decodes it back. Ids of grams never asked for are never minted.
     *
     * @var array<string,int>
     */
    private array $gramIds = [];

    /** @var list<string> gram id → canonical key string (decode table) */
    private array $gramOrder = [];

    /**
     * Intern a gram digest to the dictionary's canonical key string.
     * Content-equal keys collide on the same slot; the object stored
     * first is the one every later incidence reuses.
     *
     * roster-S51: the visibility flip makes this the codebase's ONE
     * interning grammar — the token tier's harvest (TextRunHarvester,
     * fixes roster-066) routes its window digests through this door
     * before they key the seed maps. A public `??=` dialect forked at
     * the text tier would have been the second str_contains case
     * (roster-S06 law): the digest keyspace belongs to this dictionary,
     * and the per-instance residency law of engine-011 covers text
     * grams verbatim. Keys stay byte-identical; first-interned order
     * (gramId()/gramForKey()) is untouched.
     */
    public function intern(string $digest): string
    {
        return $this->gramDictionary[$digest] ??= $digest;
    }

    /**
     * Stable dictionary id for a gram key already bagged by this
     * instance, or null if the digest has never been interned here.
     * Same digest → same int for the instance's lifetime.
     */
    public function gramId(string $digest): ?int
    {
        $canonical = $this->gramDictionary[$digest] ?? null;
        if ($canonical === null) {
            return null; // never-minted — mirrors S18a's -1 sentinel idiom
        }
        $id = $this->gramIds[$canonical] ?? -1;
        if ($id === -1) {
            $id = count($this->gramOrder);
            $this->gramIds[$canonical] = $id;
            $this->gramOrder[]         = $canonical;
        }
        return $id;
    }

    /**
     * Canonical digest key behind a gramId(), or null for an id that
     * was never minted (out of range or negative).
     */
    public function gramForKey(int $id): ?string
    {
        return $this->gramOrder[$id] ?? null;
    }

    /** Number of distinct gram keys this fingerprinter has interned. */
    public function dictionarySize(): int
    {
        return count($this->gramDictionary);
    }

    /**
     * @return array<string|int,int> n-gram → count. Keys are xxh64 hex strings
     *                                  in normal mode — shared across bags via
     *                                  the master gram dictionary, but identical
     *                                  in content and order to the pre-interning
     *                                  build; the digest as a positive 63-bit
     *                                  int (sign bit cleared) when lowMemory
     *                                  is enabled via CompactNgramBag::compact().
     */
    public function fingerprint(Node $node): array
    {
        // engine-S33 (php-dup-finder-engine-034): the stream this method
        // windows is the one stream the block needs. In the preprocess
        // hot order (normalize → hash → fingerprint) SubtreeHasher just
        // walked the node and parked its stream, so take it — the walk
        // behind a block's two fingerprints becomes ONE walk. Anywhere
        // else (this call stands alone, or the park belongs to another
        // node) the take misses and the walk below is exactly the
        // pre-S33 path: the same list<string> from the same serializer.
        $tokens = SubtreeHasher::takeCanonicalStream($node)
            ?? AstSerializer::tokens($node);
        // engine-S28 (php-dup-finder-engine-030): no standalone fold
        // copies here any more — $this->tokenFold runs fold (both
        // modes) and the mode-gated strip element-wise as the rolling
        // pass reads, so the raw stream goes straight into the join.
        // Coarsening the identifier alphabet can only merge gram keys
        // (multiset Jaccard is monotone under token identification),
        // which is the whole point of item 1.1; numbered mode never
        // strips → byte-identical grams.
        return $this->bagFromStream($tokens, $this->tokenFold);
    }

    /**
     * Item 7.1: bag a ready-made token stream (the native token tier's
     * blanked non-PHP alphabet) through the EXACT gram algebra this class
     * applies to AST streams — same window width, same join/substr byte
     * algebra, same master dictionary, same low-memory compaction. The
     * one-formula law of the 7.1 design: the text tier must not fork a
     * dialect, so it rides the only door this class already has to a bag.
     *
     * No foldStamps/strip pass here: those maps rewrite PHP serialization
     * details (`__CALL_name`, `__V1` counters) that do not exist in the
     * blanked text alphabet — folding them in would be a walk over a
     * stream that cannot carry what they look for.
     *
     * @param list<string> $tokens
     * @return array<string|int,int> same bag contract as {@see fingerprint()}
     */
    public function fingerprintTokens(array $tokens): array
    {
        return $this->bagFromStream($tokens);
    }

    /**
     * The roll-window gram mint itself: every width-$n window of the
     * stream (EOS-padded so sub-window streams still produce exactly one
     * gram), hashed xxh64 over the joined bytes. Order-preserving: index
     * $k of the result is the window starting at token $k. This is the
     * single formula behind BOTH the AST bags and (item 7.1) the token
     * tier's harvest seeds and text bags — engine-034's byte-algebra
     * argument (see below) holds verbatim for any token content.
     *
     * Optional fold-on-read (engine-S28, php-dup-finder-engine-030):
     * $onRead is applied to each token as the pass reads it — before
     * its length feeds the offset table, before its bytes enter the
     * join — and NEVER to the <EOS> pad sentinels. The result is
     * identical to pre-mapping the whole array:
     *   windows($t, $n, $f) === windows(array_map($f, $t), $n)
     * because the fold preserves element count and the offset walk
     * measures post-fold bytes either way. Fingerprinters pass their
     * stamp fold through here so a block's raw token stream is read
     * exactly once; null (the token tier, harvest seeds) keeps the
     * stream verbatim, as item 7.1 requires.
     *
     * @param list<string> $tokens
     * @param int<2, max>  $n
     * @param \Closure(string): string|null $onRead per-token fold applied on read
     * @return list<string> xxh64 digest per window, in stream order
     */
    public static function windows(array $tokens, int $n, ?\Closure $onRead = null): array
    {
        if ($n < 2) {
            throw new \InvalidArgumentException('n must be >= 2');
        }
        // Roll-window gram minting (engine-S33, engine-034's second
        // half; S28's fold rides this same walk): join the stream ONCE
        // and cut every window out of it, instead of paying an
        // array_slice plus an n-element implode per gram. The bytes are
        // identical by pure byte algebra —
        //   substr(implode($sep, $tokens), $start[$i],
        //        $start[$i + $n] - $start[$i] - $sepLen)
        //     === implode($sep, array_slice($tokens, $i, $n))
        // holds for any token content, because $start[$k] is the byte
        // offset where token k begins and $start[$k + 1] - $sepLen is
        // where it ends, so the substring is exactly the tokens of the
        // window joined by the same single separator the old implode
        // wrote. Digests, insertion order and counts therefore do not
        // move: that is the acceptance claim, fenced against the
        // slice/implode replica oracle in
        // {@see \Phpdup\Tests\Unit\Fingerprint\NgramFingerprintTest::legacyBag()}
        // over the fixtures and a seeded generated corpus.
        //
        // The join itself now accumulates token-by-token (append form:
        // every written cell carries its separator, the extra trailing
        // separator byte is outside every slice because $start[count]
        // keeps the pre-S28 value — virtual trailing cell — and the
        // window length subtracts $sepLen), which is what lets the fold
        // happen at read time instead of in a copied intermediate array.
        //
        // What this removes is the per-gram overhead: one n-slot array
        // allocation (n zval copies) plus implode's element walk, G
        // times per block, replaced by one O(1)-per-token offset pass
        // and one memcpy per gram — and, since S28, two full-stream
        // array copies per block. The hash() call still dominates the
        // loop; the win is the walk-sharing above, these G dropped
        // allocations, and the dropped folds — measured and disclosed
        // in the step's report (engine-034's 20-40% preprocess-CPU
        // estimate is a claim to check, not to assert).
        $sep    = Delimiters::NGRAM_SEP;
        $sepLen = strlen($sep);
        $eos    = '<EOS>';
        $eosLen = strlen($eos) + $sepLen;

        $stream = '';
        /** @var list<int> $start byte offset of token $k; sentinel at index $count */
        $start  = [];
        $offset = 0;
        foreach ($tokens as $token) {
            if ($onRead !== null) {
                $token = $onRead($token);
            }
            $start[]  = $offset;
            $stream  .= $token . $sep;
            $offset  += strlen($token) + $sepLen;
        }
        $count = count($start);
        if ($count < $n) {
            // pad with sentinels so very short blocks still produce ngrams
            // (the fold never rewrites a pad — the old shape padded after
            // mapping too, so the sentinel bytes are identical here)
            do {
                $start[]  = $offset;
                $stream  .= $eos . $sep;
                $offset  += $eosLen;
                $count++;
            } while ($count < $n);
        }
        $start[] = $offset;

        $keys  = [];
        $upper = $count - $n;
        for ($i = 0; $i <= $upper; $i++) {
            $keys[] = hash(
                'xxh64',
                substr($stream, $start[$i], $start[$i + $n] - $start[$i] - $sepLen),
            );
        }
        return $keys;
    }

    /**
     * Shared bag tail: intern every window digest of the stream through
     * the master gram dictionary (engine-011) and compact under
     * --low-memory. Reached only through fingerprint()/fingerprintTokens()
     * so the Node path and the token path can never drift apart.
     *
     * @param list<string>                $tokens already-normalized stream
     * @param \Closure(string): string|null $onRead fold-on-read for the
     *                                            rolling pass (engine-S28);
     *                                            null = verbatim stream
     * @return array<string|int,int>
     */
    private function bagFromStream(array $tokens, ?\Closure $onRead = null): array
    {
        $keys = self::windows($tokens, $this->n, $onRead);

        $bag = [];
        foreach ($keys as $key) {
            // Intern through the master gram dictionary: the fresh hash()
            // output dies after the lookup, and the bag slot points at the
            // dictionary's canonical string instead of keeping its own
            // copy (engine-011). Same key content → same bucket, same
            // order, same persisted bytes as the pre-dictionary build.
            $canonical         = $this->intern($key);
            $bag[$canonical]   = ($bag[$canonical] ?? 0) + 1;
        }

        if ($this->lowMemory) {
            // Switch to compact int-keyed bag: the full xxh64 digest stored
            // as a positive 63-bit int (sign bit cleared). Birthday math on
            // 2^63 keys crosses ~1% only around ~4.3e8 distinct grams in one
            // corpus — negligible in practice. The pre-fix 32-bit hi^lo XOR
            // fold crossed ~1% near ~9k distinct grams and merged every
            // equal-XOR pair, silently inflating bag overlap corpus-wide
            // (php-dup-finder-engine-042). The int keys use ~8 bytes vs
            // 16+ bytes for hex strings, significantly reducing RSS on
            // large codebases.
            return CompactNgramBag::compact($bag);
        }

        return $bag;
    }
}
