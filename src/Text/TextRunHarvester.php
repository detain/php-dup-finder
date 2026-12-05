<?php
declare(strict_types=1);

namespace Phpdup\Text;

use Phpdup\Fingerprint\NgramFingerprint;

/**
 * Item 7.1: cross-file maximal-match harvest over blanked token streams.
 *
 * The algorithm, in one breath: hash k-token windows (the SAME roll-window
 * algebra the AST bags use — {@see NgramFingerprint::windows()}, one
 * formula law), let shared window keys seed file pairs, extend every seed
 * left and right over the blanked streams to a maximal agreement, merge
 * overlapping runs per file, and emit what clears the floors.
 *
 * Guards, all disclosed constants:
 *  - {@see MAX_DF}: a window key living in more files than this is
 *    boilerplate (doctype lines, `{`-runs) — it seeds nothing. roster-S56
 *    (fixes roster-062): the operator's max_df knob may BIND this screen
 *    below the constant via {@see effectiveDfCap()} — null (the shipped
 *    default posture) keeps the constant, and the constant stays the ceiling;
 *  - {@see MAX_SEED_FILES_PER_KEY} (roster-S52): a key this close to the
 *    boilerplate ceiling (its df above the spread cap) forms pairs from an
 *    evenly-spaced FILE subsample, disclosed by one aggregate note — one
 *    boilerplate family can no longer monopolise the pair budget;
 *  - {@see MAX_PAIRS}: runaway pair guard for pathological corpora;
 *    the cap degrades harvest coverage honestly (a note is emitted);
 *  - {@see MAX_SEEDS_PER_PAIR}/{@see MAX_POSITION_MATCHES}: each disjoint
 *    region of a clone family needs ONE seed to extend to its maximal
 *    run, so pair work is evenly-sampled and bounded, never exhaustive;
 *    a sweep that exhausts its position budget stops early and is
 *    disclosed by a note, exactly like the pair cap (roster-S50);
 *  - {@see MAX_EXTENSION_COMPARISONS} (roster-S52): the harvest-wide WORK
 *    budget — every guard above measures input size; this one measures
 *    the token comparisons the LCE extension actually spends. Exhaustion
 *    stops further extension, lands honest in notes(), never silent;
 *  - {@see MIN_RUN_TOKENS}/{@see MIN_RUN_LINES}: floors below which a run
 *    is punctuation noise, not a clone.
 *
 * Determinism (roster-S50, fixing roster-055): the harvest is invariant
 * under reordering the input list. Survivors are ksorted and the pair
 * seeds ride that stream (roster-S53 retired the per-pair re-sort), and
 * every pairing takes its A/B role — and its share
 * of the MAX_PAIRS eviction prefix — from a CONTENT-STABLE file rank
 * (paths compared, ties by input position), never from the index the
 * caller passed. Ranking closes all three order-sensitive channels at
 * once: which pairs survive the cap, which file sweeps as A in the
 * position cross-product, and therefore which prefix of the
 * MAX_POSITION_MATCHES budget the sweep visits (the finding's probe:
 * a 90x89-position key whose aligned head is the 64th visit in one file
 * role and the 5671st in the other — swapped input silently dropped the
 * run with zero note). Where a sweep does truncate, notes() discloses it
 * as the pair cap already does; both note channels ride notes() onto the
 * run's scan_notes carrier — summary.scan_notes in the JSON payload, the
 * audit digest, and the serve report all surface them. The idiom mirrors
 * the engine's FindingId content-identity law (item 4.4), at the scale
 * of role assignment rather than finding identity.
 *
 * Memory (roster-S51, fixing roster-066): the seed census keeps ONE table
 * — the df count rides construction, not a duplicate per-file key set —
 * and every window digest is interned through the master gram dictionary
 * (NgramFingerprint::intern(), the engine-011 residency door the AST bags
 * already use). Keys stay byte-identical and first-incidence-ordered, so
 * the rank/ksort/pair determinism laws above are untouched by this leg.
 *
 * Work (roster-S52, fixing roster-065): pair formation used to materialise
 * each pair's FULL shared-key membership set (Σ over keys of C(df,2) inserts
 * and resident slots — 20.1M entries and 1.44 GB on the 320-file near-clone
 * corpus, a fatal 4 GB OOM at 1,600 files) and the extension leg re-derived
 * the same maximal agreement from every one of its seeds inside one pair
 * (~25.8B token comparisons, 132 s of the 145 s run). The fix bounds both:
 * seeds arrive SPREAD not as memberships — formation runs in two passes over
 * the same ksorted key stream (counts, then evenly-spaced rank selection),
 * so resident slots become pairs × ≤ MAX_SEEDS_PER_PAIR; near-boilerplate
 * keys (df above MAX_SEED_FILES_PER_KEY) pair from an evenly-spaced file
 * subsample; a per-pair seen-anchor set walks each maximal agreement once
 * per pair (every further anchor inside a proven-equal window at the same
 * shift re-derives the identical interval — the walk stops at the first
 * mismatch on each side, which is position-independent); and the harvest-
 * level extension-comparison budget bounds the worst case with a note.
 * Exhaustive equals spread whenever nothing exceeds a cap — the small
 * corpora under MAX_DF seed exactly as before, pinned both at the sample()
 * door and at the rank-set seam, and the DEFAULT goldens do not feed the
 * text tier at all (their fixture dirs hold one .php file each, and the
 * tier is opt-in), so the byte-frozen snapshots cannot move with this leg.
 *
 * Ids (roster-S53, fixing roster-069): candidate-pair keys are the
 * order-encoded ints pairId() mints (a*F+b, endpoints in rank order —
 * injective mod F, bounded by F² ≤ PHP_INT_MAX for any corpus that can
 * exist), replacing the delimiter-string mint and its explode/(int)
 * re-parse at the extension door. The per-pair sort() retired with the
 * re-parse: pass B appends seeds in the one ksorted key stream, a
 * subsequence of a sorted stream is sorted, and the array-key
 * comparator ksort runs is the order those values take under a sort
 * anyway (the numeric-string wrinkle — all-digit xxh64 digests coerce
 * to int keys the moment they key a map — can reorder the FULL stream
 * against a bytes-sort, never a pair's list against its own stream;
 * probe census in reviews/exec/roster-S53.impl.md). The flat int-keyed
 * pair map iterates in creation order, so extension walks — and the
 * run emission they seed — keep the exact sequence of the old code.
 *
 * Pumps (roster-S55, fixing roster-068): harvest() ran as ONE un-yielded
 * call — the TUI froze for the tier's whole minutes, and the cap notes
 * that explain a truncated run surfaced only after the stall. segments()
 * splits the SAME legs (window census, df seeding, two-pass pair
 * formation, extension, interval merge) into a generator of
 * {phase, done, total} ticks that PreprocessStage pumps on its existing
 * YIELD_EVERY repaint contract; the cap disclosures are pushed at the
 * legs they bound — the spread notes ride the 'formed' seam, the work-
 * budget note rides the FIRST trip with an exactly predicted census
 * (once spent, the budget cannot recover, so every later pair trips at
 * its first unseen anchor: the count is final the moment the first trip
 * lands) — so a capped run tells the user WHILE it still works. The
 * final notes() list, its fixed channel order, and the run emission
 * order are unchanged: harvest() is now the drain wrapper, byte-
 * identical by construction, and the S53 ksort-single-venue /
 * creation-order-iteration laws ride untouched through the seams.
 * Fork-parallel per-file tokenization (a WorkerPool split) is NOT a leg
 * here: pair formation is corpus-global by nature, so only the hashing
 * walk could fork while every join after it is global — that split
 * stays a design note (reviews/exec/roster-S55.impl.md).
 */
final class TextRunHarvester
{
    /** Smallest run that reports — 24 blanked tokens is a real statement, not a call. */
    public const MIN_RUN_TOKENS = 24;

    /** A run must span at least this many source lines (copy-paste is a multi-line act). */
    public const MIN_RUN_LINES = 4;

    /** Window keys appearing in more files than this are boilerplate; they never seed. The max_df knob may bind the live screen BELOW it — {@see effectiveDfCap()} (roster-S56). */
    public const MAX_DF = 64;

    /** Runaway guard on candidate file-pairs (disclosed via a harvest note when hit). */
    public const MAX_PAIRS = 200_000;

    /** Evenly-spaced window seeds taken per candidate pair. */
    public const MAX_SEEDS_PER_PAIR = 40;

    /**
     * roster-S52: a surviving key whose df exceeds this seeds its pairs
     * from at most this many evenly-spaced files of its rank-ordered list
     * (the cap mirrors MAX_SEEDS_PER_PAIR's value on the file dimension:
     * C(40,2) = 780 pairs per key against the old C(64,2) = 2,016, so a
     * boilerplate family cannot monopolise MAX_PAIRS). Below the cap the
     * file list is exhaustive — small corpora pair exactly as before.
     */
    public const MAX_SEED_FILES_PER_KEY = 40;

    /** Position cross-product budget per seed key per pair. */
    public const MAX_POSITION_MATCHES = 64;

    /**
     * roster-S52: harvest-wide budget on token comparisons SPENT by the
     * LCE extension (the guards above all size the INPUT; none measured
     * work — the finding's point). Each executed anchor walk charges its
     * matched steps plus one terminator per direction ($l + $r + 2: the
     * boundary-stop case over-charges by ≤ 2, conservative on purpose).
     * The check runs per anchor before its walk, so one walk may spend
     * past the budget by at most its own two-sided cost before the pair
     * stops extending — the first trip ends the pair (break 2 into the
     * $tripped guard), so the census counts tripped PAIRS, one per pair.
     * Exhaustion is disclosed by one aggregate note.
     */
    public const MAX_EXTENSION_COMPARISONS = 50_000_000;

    /**
     * roster-S55 (fixes roster-068): default tick cadence of the segments()
     * seam — one {phase, done, total} pump per this many files/keys/pairs
     * inside a leg (legs always also close with a boundary tick). The
     * stage passes its own YIELD_EVERY; this default keeps a standalone
     * drain painting at the same rhythm as the walks it mirrors.
     */
    public const TICK_EVERY = 32;

    /** @var list<string> human-readable disclosure rows (caps hit etc.); CLI surfaces them verbose */
    private array $notes = [];

    /** @var int<0, max> seed sweeps whose position budget truncated, consumed (and reset) by the budget note — at the first work trip when one lands, else at the extension leg's close (roster-S50, re-timed by roster-S55) */
    private int $exhaustedSweeps = 0;

    /** @var int<0, max> surviving keys whose file list the df spread cap subsampled, consumed (and reset) by the 'formed'-seam note (roster-S52, pushed at the seam since roster-S55) */
    private int $spreadKeys = 0;

    /** @var int<0, max> pairs whose shared-key set the seed spread cap subsampled, consumed (and reset) by the 'formed'-seam note (roster-S52, pushed at the seam since roster-S55) */
    private int $spreadPairs = 0;

    /** @var int<0, max> token comparisons the extension leg spent this run (roster-S52 work counter) */
    private int $extensionComparisons = 0;

    /** @var int<0, max> pairs that stopped extending on the spent work budget, consumed (and reset) at the first trip (roster-S55) or by the harvest-end fallback when the budget never trips (roster-S52) */
    private int $workTrippedPairs = 0;

    /**
     * Harvest-wide digest dictionary (roster-S51): the window keys are
     * interned through NgramFingerprint::intern() before they key $pos /
     * $df / $byKey, so a digest living in a thousand files allocates one
     * zend_string, not a thousand (engine-011 residency at the text
     * tier). Per-instance by the same law as the AST bags: this object
     * is constructed at the door from the harvest's own $n — one knob
     * with the fingerprinter, one dictionary per run, no static bleed
     * across serve/watch harvests (testDictionaryIsPerFingerprinterInstance).
     */
    private readonly NgramFingerprint $digests;

    /**
     * @param int<2, max>                $n                        window width — the tier's configured ngram_size, one knob with the AST bags
     * @param int<1, max>                $maxExtensionComparisons   harvest work budget; the constant default is the shipping value, the
     *                                                             seam exists so a test can watch the budget bite without minting the
     *                                                             50 M-comparison corpus (roster-S52; single-arg callers are unaffected)
     * @param int<1, max>                $maxPairs                  candidate-pair runaway cap; the constant default is the shipping
     *                                                             value, the seam exists so a test can watch the cap note fire
     *                                                             INSIDE the forming legs (roster-S55; two-arg callers unaffected)
     * @param int<2, max>|null           $maxSharedFiles            effective df ceiling for the seeding screen (roster-S56,
     *                                                             fixes roster-062): null — the shipping default — keeps
     *                                                             {@see MAX_DF} verbatim; an int BINDS the screen below the
     *                                                             constant (PreprocessStage maps the operator's max_df
     *                                                             ratio through {@see effectiveDfCap()} to mint one)
     */
    public function __construct(
        private readonly int $n = 5,
        private readonly int $maxExtensionComparisons = self::MAX_EXTENSION_COMPARISONS,
        private readonly int $maxPairs = self::MAX_PAIRS,
        private readonly ?int $maxSharedFiles = null,
    ) {
        // roster-S47: the declared int<2, max> becomes an entry door, in the
        // CliReporter promoted-validation idiom (Invalid <Class> <field>
        // …). The refusal text is static on purpose: with @param int<2, max>
        // the rejected branch is `never` to the analysers, so the bad value
        // cannot be interpolated — the exact posture of the sibling mint
        // NgramFingerprint::windows() (:241-245), whose <2-only guard this
        // door mirrors at construction, before harvest allocates a window.
        // Parity law: windows() carries no upper bound either; this leg is
        // the <2 one only (open upper-bound question rides the report rows).
        if ($n < 2) {
            throw new \InvalidArgumentException('Invalid TextRunHarvester n (expected int<2, max>)');
        }
        // roster-S52: the work-budget seam carries the same promoted-
        // validation door as $n above (static refusal, int<1, max> narrows
        // the rejected branch to never for the analysers). A zero budget
        // would silently extend nothing while every guard note stayed
        // silent — fail fast at the door instead.
        if ($maxExtensionComparisons < 1) {
            throw new \InvalidArgumentException('Invalid TextRunHarvester maxExtensionComparisons (expected int<1, max>)');
        }
        // roster-S55: the pair cap joins the seam family with the same
        // promoted-validation door (static refusal, the rejected branch
        // narrows to never for the analysers, S47 posture), so a test can
        // watch the cap note fire INSIDE the forming legs without minting
        // a 200k-pair stream (S52's precedent for the work budget).
        if ($maxPairs < 1) {
            throw new \InvalidArgumentException('Invalid TextRunHarvester maxPairs (expected int<1, max>)');
        }
        // roster-S56: the df-ceiling seam joins the family with the same
        // promoted-validation door (static refusal, S47 posture). Below 2 is
        // not a state the mapping can express — the screen's own >= 2 leg is
        // its floor — and the null default means "unbound", so only the
        // int branch is guarded.
        if ($maxSharedFiles !== null && $maxSharedFiles < 2) {
            throw new \InvalidArgumentException('Invalid TextRunHarvester maxSharedFiles (expected int<2, max> or null)');
        }
        $this->digests = new NgramFingerprint($n);
    }

    /**
     * Map the operator's max_df ratio (Config::$maxDocumentFrequency) onto
     * the token tier's seeding screen (roster-S56, fixes roster-062 — the
     * knob was documented-inert here while the AST tier read it):
     *
     *     n_eff = max(2, min(MAX_DF, ceil(ratio × corpusFiles)))
     *
     * - ceil rounds the file-share UP: a key living in exactly
     *   ceil(ratio × corpusFiles) files is still inside the cap. Same
     *   rounding direction as the AST tier's NgramInvertedIndex::maxDfFor,
     *   so one knob reads one grain on both tiers;
     * - the min() saturates at MAX_DF: ratio = 1 is a byte-identical no-op
     *   of the pre-knob screen, and the constant stays the hard ceiling the
     *   pair-budget guard roster-S52 was minted under;
     * - the max(2) floor collapses ratio → 0 onto the screen's existing
     *   ≥ 2 leg; the roster-S48 below-window gate stays COMPOSED, not fought
     *   — files below the n-window never reach this screen whatever the cap.
     *
     * corpusFiles is the number of files the harvest is actually reading
     * (admitted text files — post the roster-S54 size gate, not the scanned
     * total), so the ratio lands against the tier's real denominator.
     *
     * Callers pass null — never a computed 64 — at the shipped default so
     * DEFAULT-OFF runs keep the tier's constant posture verbatim
     * (PreprocessStage::tokenTierDfCap owns that sentinel).
     */
    public static function effectiveDfCap(int $corpusFiles, float $ratio): int
    {
        return max(2, min(self::MAX_DF, (int) ceil($corpusFiles * $ratio)));
    }

    /**
     * @param list<TextFileTokens> $files
     * @return list<TextRun> maximal runs, one per (file, merged interval)
     */
    public function harvest(array $files): array
    {
        // roster-S55 (fixes roster-068): drain wrapper over the segmented
        // legs. A non-cooperative consumer gets the pre-S55 path byte for
        // byte — full harvest, notes() as before (same list, same fixed
        // channel order). src/ callers enumerated: this method's only
        // production consumer is PreprocessStage's pump, which now rides
        // segments() directly; the harvest() surface stays for tests and
        // any harness built on it (TextRunHarvesterTest et al.).
        $segments = $this->segments($files);
        foreach ($segments as $_tick) {
            // drain to the return value; ticks are for cooperative pumps
        }

        return $segments->getReturn();
    }

    /**
     * roster-S55 (fixes roster-068): harvest() segmented behind a
     * generator seam so a cooperative consumer (PreprocessStage's TUI
     * pump) repaints through the minutes-long tier instead of freezing
     * on one un-yielded call. Each yield is a phase tick
     * {phase, done, total}; the leg-boundary phases (windows, formed,
     * extended, merged) close every run, the ramp phases (census,
     * seeding, forming-a, forming-b, extending, merging) fire every
     * $every units of that leg's work. Drain the generator and
     * getReturn() yields the byte-identical run list.
     *
     * The $every knob is eager-validated BEFORE the generator defers its
     * body (a generator's checks would otherwise wait for the first
     * advance — a misuse that dies at the door, not at the pump).
     *
     * @param list<TextFileTokens> $files
     * @param int                  $every tick cadence in files/keys/pairs; int<1, max> at the door
     * @return \Generator<int, array{phase: string, done: int, total: int}, mixed, list<TextRun>>
     */
    public function segments(array $files, int $every = self::TICK_EVERY): \Generator
    {
        // same promoted-validation family as the ctor doors (S47 posture:
        // static refusal; int<1, max> narrows the rejected branch to never)
        if ($every < 1) {
            throw new \InvalidArgumentException('Invalid TextRunHarvester every (expected int<1, max>)');
        }

        return $this->harvestSegments($files, $every);
    }

    /**
     * The harvest legs, verbatim, with the seams threaded between them
     * (roster-S55). Determinism contract: the seam changes WHEN notes are
     * pushed and WHEN ticks surface, never WHAT the final notes() list
     * says (the fixed channel order pair-cap, df-spread, seed-spread,
     * position, work is preserved by push-site order — position and work
     * ride the first trip, whose counters are proven final there: every
     * later pair trips at its first unseen anchor before the position
     * sweep can grow and never recovers the budget) nor the order runs
     * are emitted in (S50's rank law, S53's ksort single venue and
     * insertion-order int ids all untouched). Abandonment: a consumer
     * that stops draining mid-leg leaves the disclosure counters
     * un-reset; the stage's cancel path drains silently instead (the
     * tier's output stays the atomic unit S54 pins), and a harvester
     * object reused across runs must complete each drain.
     *
     * @param list<TextFileTokens> $files
     * @return \Generator<int, array{phase: string, done: int, total: int}, mixed, list<TextRun>>
     */
    private function harvestSegments(array $files, int $every): \Generator
    {
        $fileCount = count($files);
        // roster-S56: the seeding screen's live ceiling — the knob-bound cap
        // when the venue mapped one, else the constant (shipping posture).
        $maxShared = $this->maxSharedFiles ?? self::MAX_DF;
        /** @var array<int, array<string, list<int>>> $pos  file index → window key → start offsets */
        $pos = [];
        // roster-S51 (fixes roster-066): df is counted AT CONSTRUCTION. The
        // retired $seen[$fi][$key] = true table was a pure duplicate of
        // array_keys($pos[$fi]) — same key contents, same insertion order
        // (both open a slot exactly at a key's first incidence in the same
        // walk), at the price of one extra bucket per distinct key per file
        // (the finding's 1.3M-slot census). `!isset($pos[$fi][$key])` before
        // the push fires on precisely that event, so the df walk and the
        // byKey walk below read $pos's own keys and touch no second table.
        /** @var array<string, int<1, max>> $df  window key → files containing it (counted at construction) */
        $df = [];
        $seen = 0; // roster-S55: census tick counter
        foreach ($files as $fi => $ft) {
            // roster-S55: the hash/intern walk is the tier's minutes-long
            // leg — tick every $every files so the pump repaints inside it.
            if (++$seen % $every === 0) {
                yield ['phase' => 'census', 'done' => $seen, 'total' => $fileCount];
            }
            // roster-S48 (fixes roster-059): below-window files are pre-filters,
            // never candidates. A stream shorter than one window still mints
            // exactly one key because windows() EOS-pads it — but '<EOS>' is not
            // a word in the blanked alphabet (idents/numbers/strings collapse to
            // single 'I'/'N'/'S' bytes, every other token is one character wide:
            // a printable ASCII punct byte, a whole UTF-8 sequence since
            // roster-063, or the replacement marker — never the sentinel), so a
            // pad key can only ever meet another pad key: the files
            // it pairs are all below-window too, and no agreement seeded there
            // can clear MIN_RUN_TOKENS — extension dies at both bounds of a
            // position-0 seed, so the run length is exactly $n, under the
            // configured floor at every n this tier ships (n ≤ 10 < 24; the CLI
            // bound). The MAX_DF screen catches only the > 64-file masses; the
            // 2..64 band leaked through: 64 identical stubs burned C(64,2) =
            // 2,016 of the MAX_PAIRS budget per bucket, and those slots are the
            // real pairs the cap note later mourns (roster-S50's channel).
            // What this skip CHANGES: below-window files enter neither $pos nor
            // the df census, so pad buckets never seed and their slots go free.
            // What it does NOT change: windows() padding itself (the AST bags,
            // text bags and fingerprintTokens consumers keep their short-block
            // gram — untouched, byte-for-byte); the run output of any pair that
            // exists today (pad pairs emitted nothing: dead work, not hidden
            // detections); and files with EXACTLY n tokens, whose single window
            // is a real (unpadded) key and still seeds — the guard is strict <.
            if (count($ft->blanked()) < $this->n) {
                continue;
            }
            $keys = NgramFingerprint::windows($ft->blanked(), $this->n);
            if ($keys === []) {
                continue; // shorter than one window: nothing to seed, nothing to say
            }
            foreach ($keys as $offset => $key) {
                // roster-S51: harvest-wide digest interning through the ONE
                // interning door (NgramFingerprint::intern(), engine-011) —
                // the fresh hash() output dies after the lookup and every
                // map below keys off the dictionary's canonical string. The
                // mint-per-incidence in windows() is untouched (acceptance
                // 3): interning absorbs its allocations, it does not move
                // them, and a digest's bytes are identical either way.
                $canonical = $this->digests->intern($key);
                if (!isset($pos[$fi][$canonical])) {
                    $df[$canonical] = ($df[$canonical] ?? 0) + 1;
                }
                $pos[$fi][$canonical][] = $offset;
            }
        }

        /** @var array<string, list<int>> $byKey  survivors only, key → files containing it */
        $byKey = [];
        // roster-S50: membership is inserted in CONTENT-STABLE file rank
        // (paths compared, ties broken by input position), never in input
        // index order. $byKey's file lists feed pair formation twice over:
        // the minted pair id (roster-S53: an order-encoded int) orders its
        // endpoints by rank, so the pair's
        // A/B role — which file sweeps the position cross-product outer,
        // and which prefix of MAX_POSITION_MATCHES budget the sweep visits —
        // is fixed by content, and the MAX_PAIRS eviction prefix keeps only
        // the rank-lowest pairs, again by content. Swapping the input list
        // re-derives the same roles, the same budget prefix and the same
        // runs (mirrors the engine's FindingId content-identity law).
        /** @var list<int> $rankOrder */
        $rankOrder = array_keys($files);
        usort($rankOrder, static fn (int $x, int $y): int => $files[$x]->file <=> $files[$y]->file ?: $x <=> $y);
        $wseen = 0; // roster-S55: seeding-walk tick counter
        foreach ($rankOrder as $fi) {
            // roster-S55: this walk reads $pos's per-file key tables (the
            // S51 census can hold >1M slots) — tick every $every files.
            if (++$wseen % $every === 0) {
                yield ['phase' => 'seeding', 'done' => $wseen, 'total' => $fileCount];
            }
            // roster-S51: $pos[$fi] enumerates this file's distinct keys in
            // exactly the order the retired $seen[$fi] table did (shared
            // first-incidence insertion), so the survivor lists below keep
            // their rank order, ksort's output, and pair determinism —
            // byte-identical to the pre-S51 census.
            foreach ($pos[$fi] ?? [] as $key => $_) {
                if ($df[$key] >= 2 && $df[$key] <= $maxShared) {
                    $byKey[$key][] = $fi;
                }
            }
        }
        ksort($byKey);

        // roster-S55 post-windows seam: the seed census is complete and the
        // one sort venue has fixed the key stream (S53); the pair-forming
        // legs below run over $keyTotal keys.
        $keyTotal = count($byKey);
        yield ['phase' => 'windows', 'done' => $keyTotal, 'total' => $keyTotal];

        // roster-S52 (fixes roster-065), pair formation in TWO passes over
        // the same ksorted key stream — seeds arrive SPREAD, never as full
        // memberships. Pass A counts each pair's shared-key total and mints
        // the pair set; pass B replays the identical stream and appends a
        // key to a pair only at an evenly-spaced rank of that pair's total,
        // so the resident surface is pairs × ≤ MAX_SEEDS_PER_PAIR seeds,
        // not the old Σ over keys of C(df,2) membership slots (measured
        // before the fix: 20.1M entries / 1.44 GB on the 320-file near-clone
        // corpus, fatal OOM at 1,600 files). Both passes apply the df spread
        // cap identically, so their streams — and pass B's eviction break
        // mirroring pass A's — are the same walk; pass B never sees a pair
        // pass A did not create. Exhaustive equals spread below both caps
        // (spreadRankSet emits every rank when total ≤ cap), so corpora
        // under MAX_SEEDS_PER_PAIR shared keys per pair and
        // MAX_SEED_FILES_PER_KEY files per key form byte-identical seed
        // lists to the old exhaustive walk — the DEFAULT goldens never
        // reach this code at all (one .php file per fixture dir, tier
        // opt-in), and the unit corpora below MAX_DF prove equality.
        // roster-S50's rank/role and eviction-prefix laws ride unchanged:
        // $fl is still rank-ordered (built off $rankOrder above), ids still
        // take rank-low endpoints first (roster-S53 mints the id as an int
        // instead of a delimited string), ksort still fixes the stream.
        // roster-S48's below-window pre-filter still runs before any of
        // this, so pad buckets never reach the pair budget either.
        // roster-S53: the pair-id radix. Endpoints are file indices — list
        // offsets below count($files) — so a*F+b is injective over minted
        // pairs and every id stays under F*F ≤ PHP_INT_MAX.
        // (roster-S55: $fileCount = count($files) hoisted to the leg head —
        // the census tick total needs it before this point.)
        /** @var array<int, int<1, max>> $pairKeyCount  pair id (a*F+b) → shared-key total */
        $pairKeyCount = [];
        /** @var array<int, list<string>> $pairSeeds  pair id (a*F+b) → spread seed list */
        $pairSeeds = [];
        $pairCount = 0;
        $kDone     = 0; // roster-S55: pass A tick counter
        foreach ($byKey as $key => $fl) {
            // roster-S55: per-K forming seam — pair formation is the leg the
            // MAX_PAIRS cap note bounds; that note is pushed inline below and
            // rides the next tick's flush, BEFORE any extension work starts.
            if (++$kDone % $every === 0) {
                yield ['phase' => 'forming-a', 'done' => $kDone, 'total' => $keyTotal];
            }
            if (count($fl) > self::MAX_SEED_FILES_PER_KEY) {
                // near-boilerplate crowd: one family must not buy 2,016
                // slots per key out of MAX_PAIRS — seed from an evenly-
                // spaced file subsample (S49's endpoint-inclusive map:
                // first and last rank file always ride, so the family
                // still forms pairs covering its cross-run anchors).
                $this->spreadKeys++;
                $fl = $this->sample($fl, self::MAX_SEED_FILES_PER_KEY);
            }
            $c = count($fl);
            for ($x = 0; $x < $c; $x++) {
                for ($y = $x + 1; $y < $c; $y++) {
                    $id = self::pairId($fl[$x], $fl[$y], $fileCount);
                    if (!isset($pairKeyCount[$id])) {
                        if ($pairCount >= $this->maxPairs) {
                            // roster-S55: the cap reads the seam value (default
                            // is the constant — byte-identical note and refusal
                            // for every shipped caller), and the note lands
                            // HERE, mid-formation, not at the harvest tail.
                            $this->notes[] = sprintf(
                                'token tier: candidate-pair cap %d reached; remaining files kept their seed keys but formed no new pairs this run',
                                $this->maxPairs,
                            );
                            break 3;
                        }
                        $pairKeyCount[$id] = 0;
                        $pairSeeds[$id]    = [];
                        $pairCount++;
                    }
                    $pairKeyCount[$id]++;
                }
            }
        }

        /** @var array<int, array<int, true>> $spreadRanks  shared-key total → sampled rank set */
        $spreadRanks = [];
        /** @var array<int, int<0, max>> $pairRank  pair id (a*F+b) → keys seen so far in pass B */
        $pairRank = [];
        $bDone    = 0; // roster-S55: pass B tick counter
        foreach ($byKey as $key => $fl) {
            // roster-S55: per-K seam on the seed-admission replay (same
            // ksorted stream pass A walked, so the same $keyTotal total).
            if (++$bDone % $every === 0) {
                yield ['phase' => 'forming-b', 'done' => $bDone, 'total' => $keyTotal];
            }
            if (count($fl) > self::MAX_SEED_FILES_PER_KEY) {
                $fl = $this->sample($fl, self::MAX_SEED_FILES_PER_KEY); // same deterministic map as pass A
            }
            $c = count($fl);
            for ($x = 0; $x < $c; $x++) {
                for ($y = $x + 1; $y < $c; $y++) {
                    $id = self::pairId($fl[$x], $fl[$y], $fileCount);
                    if (!isset($pairSeeds[$id])) {
                        break 3; // pass A stopped creating pairs at this exact stream position
                    }
                    $total = $pairKeyCount[$id];
                    if ($total > self::MAX_SEEDS_PER_PAIR && !isset($spreadRanks[$total])) {
                        $spreadRanks[$total] = self::spreadRankSet($total, self::MAX_SEEDS_PER_PAIR);
                    }
                    $r = $pairRank[$id] ?? 0;
                    // below the cap every rank rides (exhaustive == spread);
                    // above it, only the S49 floor-map ranks seed the pair.
                    if ($total <= self::MAX_SEEDS_PER_PAIR || isset($spreadRanks[$total][$r])) {
                        $pairSeeds[$id][] = $key;
                    }
                    $pairRank[$id] = $r + 1;
                }
            }
        }
        foreach ($pairKeyCount as $total) {
            if ($total > self::MAX_SEEDS_PER_PAIR) {
                $this->spreadPairs++;
            }
        }

        // roster-S55 (fixes roster-068): the two spread disclosures are
        // re-anchored at the 'formed' seam — they bound pair FORMATION, so
        // they land BEFORE the extension leg they predict spend into (the
        // old tail position left a capped corpus silent through the
        // harvest's longest work). Channel order preserved: the note bodies
        // below ride in the original [df-spread, seed-spread] order and
        // still precede position/work (which push later, mid-leg).
        //
        // roster-S52 (fixes roster-065): the two spread channels disclose
        // the same way the pair cap does — ONE aggregate line per channel,
        // pair-cap dialect, riding the existing notes() → scan_notes
        // carrier (no new payload key, no schema event). The df-spread
        // line names how many near-boilerplate keys paired from a file
        // subsample; the seed-spread line, how many pairs subsampled their
        // shared-key set. Fixed channel order (df before seeds) keeps the
        // note list byte-stable across repeat harvests.
        if ($this->spreadKeys > 0) {
            $this->notes[] = sprintf(
                'token tier: df spread cap %d applied to %d window key%s; their pairs formed from an evenly-spaced file subsample (a boilerplate family cannot monopolise the pair budget)',
                self::MAX_SEED_FILES_PER_KEY,
                $this->spreadKeys,
                $this->spreadKeys === 1 ? '' : 's',
            );
            $this->spreadKeys = 0;
        }
        if ($this->spreadPairs > 0) {
            $this->notes[] = sprintf(
                'token tier: seed spread cap %d applied to %d candidate pair%s; seeds sampled evenly-spaced from larger shared-key sets',
                self::MAX_SEEDS_PER_PAIR,
                $this->spreadPairs,
                $this->spreadPairs === 1 ? '' : 's',
            );
            $this->spreadPairs = 0;
        }
        // roster-S55 'formed' seam: formation closed, seeds resident,
        // disclosures flushed — the extension legs start here.
        yield ['phase' => 'formed', 'done' => $keyTotal, 'total' => $keyTotal];

        /** @var array<int, list<array{0:int, 1:int}>> $intervals  file index → [start, end) */
        $intervals = [];
        $pairTotal  = count($pairSeeds);
        $pairIndex  = -1; // roster-S55: position in the insertion-order walk
        $budgetNote = false; // roster-S55: budget channels ride the FIRST trip once
        foreach ($pairSeeds as $id => $seeds) {
            // roster-S55: per-K seam on the extension leg — the leg the
            // work budget bounds and the one a capped run used to sit
            // unexplained through.
            if (++$pairIndex % $every === 0) {
                yield ['phase' => 'extending', 'done' => $pairIndex, 'total' => $pairTotal];
            }
            $tripsBefore = $this->workTrippedPairs;
            [$a, $b] = self::splitPairId($id, $fileCount);
            $fa = $files[$a];
            $fb = $files[$b];
            $this->extendPair($fa->blanked(), $fb->blanked(), $pos[$a], $pos[$b], $seeds, $intervals, $a, $b);
            if (!$budgetNote && $this->workTrippedPairs > $tripsBefore) {
                // roster-S55 (fixes roster-068): the budget channels ride
                // the first trip, mid-leg. The census is EXACT there, not
                // predicted-lucky: the work counter never recovers (no
                // decrement exists), so every LATER pair trips at its first
                // unseen-anchor check for exactly one increment each (fresh
                // $seenAnchors per pair, and the trip fires at visit 1 —
                // before that pair's 64-position sweep could grow
                // exhaustedSweeps, which is therefore also final here).
                // Hence: final workTripped = this pair + all later pairs,
                // byte-identical to the old tail counter.
                $budgetNote = true;
                if ($this->exhaustedSweeps > 0) {
                    $this->notes[] = sprintf(
                        'token tier: position budget %d exhausted on %d seed sweep%s; aligned positions past the budget were not compared this run',
                        self::MAX_POSITION_MATCHES,
                        $this->exhaustedSweeps,
                        $this->exhaustedSweeps === 1 ? '' : 's',
                    );
                    $this->exhaustedSweeps = 0;
                }
                $trippedFinal = $this->workTrippedPairs + $pairTotal - $pairIndex - 1;
                $this->notes[] = sprintf(
                    'token tier: extension-comparison budget %d exhausted; %d candidate pair%s stopped extending, agreements past their sampled anchors were not harvested this run',
                    $this->maxExtensionComparisons,
                    $trippedFinal,
                    $trippedFinal === 1 ? '' : 's',
                );
                $this->workTrippedPairs = 0;
            }
        }

        // roster-S50 (fixes roster-055): the position budget's silent
        // decrement gets the pair cap's disclosure shape — ONE aggregate
        // line counting the seed sweeps that truncated (the pair-cap note
        // above is the grammar venue; no second dialect, no shared
        // formatter exists to reuse). The count is per (pair, seed-key)
        // sweep. roster-S55: when the work budget tripped, this channel
        // already rode the trip (final there); this fallback is the
        // no-trip lane, landing at the extension boundary — a position-
        // only run is bounded by input size, not time-predicted work.
        if (!$budgetNote && $this->exhaustedSweeps > 0) {
            $this->notes[] = sprintf(
                'token tier: position budget %d exhausted on %d seed sweep%s; aligned positions past the budget were not compared this run',
                self::MAX_POSITION_MATCHES,
                $this->exhaustedSweeps,
                $this->exhaustedSweeps === 1 ? '' : 's',
            );
            $this->exhaustedSweeps = 0;
        }

        // roster-S52: the work budget's own exhaustion line, same aggregate
        // grammar — it is the LAST note channel, after the input-size
        // guards it bounds. roster-S55: the trip watch normally pushes at
        // the first trip, so this final-count form is the defensive lane
        // for a trip that somehow went unnoticed (counter census: it
        // cannot — the guard check runs per pair). The spend counter resets
        // with the trip count so a repeat harvest() reports (and degrades
        // on) its own work.
        if (!$budgetNote && $this->workTrippedPairs > 0) {
            $this->notes[] = sprintf(
                'token tier: extension-comparison budget %d exhausted; %d candidate pair%s stopped extending, agreements past their sampled anchors were not harvested this run',
                $this->maxExtensionComparisons,
                $this->workTrippedPairs,
                $this->workTrippedPairs === 1 ? '' : 's',
            );
            $this->workTrippedPairs = 0;
        }
        $this->extensionComparisons = 0;
        // roster-S55 'extended' seam: every sampled anchor walked or tripped.
        yield ['phase' => 'extended', 'done' => $pairTotal, 'total' => $pairTotal];

        // Merge overlapping/adjacent intervals per file, then floor-check.
        $runs   = [];
        $mSeen  = 0; // roster-S55: merge ramp counter
        $mTotal = count($intervals);
        foreach ($intervals as $fi => $list) {
            // roster-S55: per-K ramp on the last global join.
            if (++$mSeen % $every === 0) {
                yield ['phase' => 'merging', 'done' => $mSeen, 'total' => $mTotal];
            }
            usort($list, static fn (array $x, array $y): int => $x[0] <=> $y[0] ?: $x[1] <=> $y[1]);
            $ft   = $files[$fi];
            $lines = $ft->lines();
            $cur   = null;
            foreach ($list as $iv) {
                if ($cur === null) {
                    $cur = $iv;
                    continue;
                }
                if ($iv[0] <= $cur[1]) {
                    $cur[1] = max($cur[1], $iv[1]); // overlap or touch — merge
                    continue;
                }
                $runs[] = $this->emit($ft, $lines, $cur[0], $cur[1]);
                $cur    = $iv;
            }
            if ($cur !== null) {
                $runs[] = $this->emit($ft, $lines, $cur[0], $cur[1]);
            }
        }

        // roster-S55 post-merge seam: the interval merge is the final global
        // join; runs emitted here keep the creation order S50/S53 fixed.
        yield ['phase' => 'merged', 'done' => $mTotal, 'total' => $mTotal];

        return array_values(array_filter($runs));
    }

    /**
     * LCE extension for one candidate pair: every spread seed key extends
     * its shared window positions to a maximal agreement, and EVERY
     * agreement that clears the token floor is recorded on BOTH files
     * (r1 M-1: one pair can host several disjoint clone regions — keeping
     * only the longest silently loses the others; the per-file interval
     * merge dedupes overlapping and touching runs anyway).
     *
     * roster-S52 adds the pair's SEEN-ANCHOR set and the harvest work
     * budget. Distinct seed keys own disjoint position lists within one
     * file (a window start carries exactly one digest), so raw (i,j) pairs
     * never repeat — the repetition that burned 132 s was the SAME run
     * re-extended from EVERY anchor inside it (40 spread seeds of a long
     * template all walked the identical ~2,000-token agreement). A walk
     * stops at the first mismatch per direction, a position-independent
     * fact: extending any anchor whose window sits inside an already
     * proven-equal window at the SAME shift i - j re-derives exactly that
     * maximal interval, so it is seen work, not new work. Those anchors are
     * skipped for free (no walk, no charge); the per-file merge proves the
     * re-derivation was redundant all along. Every executed walk then
     * charges $l + $r + 2 comparisons against the harvest budget; once it
     * is spent the pair stops extending at its first trip (break 2 lands on
     * the $tripped guard, which ends the seeds loop — one increment per
     * tripped pair, disclosed at the harvest end — degrade-with-note, never
     * silent).
     *
     * @param list<string> $ta
     * @param list<string> $tb
     * @param array<string, list<int>> $pa
     * @param array<string, list<int>> $pb
     * @param list<string> $sharedKeys
     * @param array<int, list<array{0:int, 1:int}>> $intervals
     */
    private function extendPair(array $ta, array $tb, array $pa, array $pb, array $sharedKeys, array &$intervals, int $ia, int $ib): void
    {
        // roster-S53 (fixes roster-069): the sort($sharedKeys) that used to
        // sit here is deleted — the list arrives already sorted. Pass B
        // appends in the ksorted key stream above; a subsequence of a
        // sorted stream is sorted, and the array-key comparator ksort runs
        // is the same mixed int/string order a value sort takes (that is
        // why NO SORT_STRING flip was needed: listdiv census 0 under both
        // flags). The numeric-string wrinkle the retired guard distrusted
        // is real — all-digit xxh64 digests coerce to int keys when they
        // first key a map, leading zeros gone, and the FULL stream then
        // orders them differently from a bytes-sort — but it moves stream-
        // vs-bytes, never a pair's own list vs the stream it was appended
        // from. Probe: 204,751/204,751 pair lists unchanged by sort across
        // the corpora table in reviews/exec/roster-S53.impl.md; the one
        // sort venue stays ksort($byKey) at formation.
        $seeds = $this->sample($sharedKeys, self::MAX_SEEDS_PER_PAIR);
        $ca    = count($ta);
        $cb    = count($tb);
        /** @var array<int, list<array{0:int, 1:int}>> $seenAnchors  shift i-j → A-windows already walked to maximality */
        $seenAnchors = [];
        $tripped     = false;
        foreach ($seeds as $key) {
            $budget = self::MAX_POSITION_MATCHES;
            foreach ($pa[$key] as $i) {
                foreach ($pb[$key] as $j) {
                    if (--$budget < 0) {
                        // roster-S50: this seed sweep stops early — count it so
                        // harvest() discloses the truncation like the pair cap
                        // does. continue 3, was continue 2: the budget check is
                        // monotone within a key, so every surviving i-iteration
                        // re-tripped on its first j-visit as a dead trip; exiting
                        // both loops compares exactly the same cells (none after
                        // the spent budget) and counts the sweep once.
                        $this->exhaustedSweeps++;
                        continue 3;
                    }
                    $shift = $i - $j;
                    if (self::anchorSeen($seenAnchors[$shift] ?? [], $i, $this->n)) {
                        // same run, same alignment, already walked to its
                        // maximal bounds — re-extending it from this anchor
                        // would record the interval the merge already holds.
                        continue;
                    }
                    if ($this->extensionComparisons >= $this->maxExtensionComparisons) {
                        // roster-S52 (fix1): the work budget is spent — THIS
                        // PAIR is done. break 2 (not continue 3): PHP's
                        // continue N skips the target iteration's remaining
                        // body, so continue 3 jumped clean over the $tripped
                        // end-of-body break below and every later seed key's
                        // sweep re-tripped here, counting up to MAX_SEEDS
                        // EVENTS for one pair (r1 M1). break 2 exits the i/j
                        // loops and lands ON that guard, which ends the
                        // seeds loop: first trip wins, one increment per
                        // tripped pair, no later sweep gets a turn on it.
                        $this->workTrippedPairs++;
                        $tripped = true;
                        break 2;
                    }
                    // window equality: [i, i+n) of A and [j, j+n) of B share the digest key.
                    $l = 0;
                    while (true) {
                        $la = $i - 1 - $l;
                        $lb = $j - 1 - $l;
                        if ($la < 0 || $lb < 0) {
                            break;
                        }
                        if ($ta[$la] !== $tb[$lb]) {
                            break;
                        }
                        $l++;
                    }
                    $r = 0;
                    while (true) {
                        $ra = $i + $this->n + $r;
                        $rb = $j + $this->n + $r;
                        if ($ra < 0 || $rb < 0 || $ra >= $ca || $rb >= $cb) {
                            break;
                        }
                        if ($ta[$ra] !== $tb[$rb]) {
                            break;
                        }
                        $r++;
                    }
                    $len = $l + $this->n + $r;
                    // proven-equal region recorded for the seen-anchor test
                    // even when the floors reject the run: the equality was
                    // spent work either way, and the floor is editorial.
                    $seenAnchors[$shift][] = [$i - $l, $i - $l + $len];
                    $this->extensionComparisons += $l + $r + 2;
                    if ($len >= self::MIN_RUN_TOKENS) {
                        $intervals[$ia][] = [$i - $l, $i - $l + $len];
                        $intervals[$ib][] = [$j - $l, $j - $l + $len];
                    }
                }
            }
            if ($tripped) {
                break; // budget spent: no later sweep gets a turn on it
            }
        }
    }

    /**
     * Has an anchor window already been covered by a maximal walk at the
     * anchor's own shift? $windows are the A-starts/A-ends of agreements
     * this pair already extended at one shift i - j; an anchor [i, i+n)
     * that fits inside one of them matches, token for token, the mirror
     * span of B (the walk PROVED both spans equal and both terminated on
     * mismatch or boundary, and that mismatch sits at the same distance
     * from every interior anchor), so its walk would re-derive this very
     * interval. Same-shift membership is the alignment test: an anchor at
     * a DIFFERENT shift is a genuinely different diagonal of the (A,B)
     * grid and earns its own walk.
     *
     * @param list<array{0:int, 1:int}> $windows
     */
    private static function anchorSeen(array $windows, int $i, int $n): bool
    {
        foreach ($windows as [$start, $end]) {
            if ($start <= $i && $i + $n <= $end) {
                return true;
            }
        }
        return false;
    }

    /**
     * Evenly-spaced sample of at most $cap entries, always including first
     * and last (a maximal run is reachable from any window inside it — the
     * sample is about spread, never about coverage of all windows).
     *
     * roster-S49 (fixes roster-056): the "at most $cap" clause above is the
     * bound extendPair() budgets its per-pair work against — at most
     * MAX_SEEDS_PER_PAIR (40) seeds, each fanning into at most
     * MAX_POSITION_MATCHES (64) position comparisons — and it was FALSE
     * until this fix: the old intdiv($c-1,$cap-1) step truncated to 1 for
     * every cap < c ≤ 2·cap−1, the loop filled indices 0..cap−1, and the
     * unconditional endpoint push then appended index c−1 as entry cap+1
     * (measured at HEAD 62e0f39: c=41/78/80/120 each returned 41 seeds at
     * cap=40; c=79 happened to dedupe to 40). The over-run reached past the
     * band too (c=160/161/240 all returned 41) and the same step truncation
     * clumped the sample at the head of the list (c=78: max gap 38). The map
     * is now inclusive-floor: idx(k) = (int) floor($k*($c-1)/($cap-1)) —
     * strictly increasing for c > cap (successive difference ≥ 1, so the
     * dedup-by-key stays a safety net, never a shrinker), idx(0) = 0 and
     * idx(cap−1) = c−1 by construction (the endpoint push is gone), and the
     * count is exactly cap whenever c > cap while c ≤ cap stays exhaustive:
     * count === min(count($keys), $cap), pinned across the boundary matrix.
     * ksort retired with the step: a strictly increasing map emits positions
     * in sorted order already (pinned by the monotonic-index test).
     *
     * roster-S52 reuses this one map on the FILE dimension — pass A/B of
     * pair formation subsample a high-df key's rank-ordered file list with
     * it (list<T> widened from list<string> for that reuse; the keys and
     * its endpoint laws are value-agnostic) — and the formation stream
     * selects per-pair seed RANKS through spreadRankSet(), which routes
     * every position through spreadIndex(): one floor-map definition, two
     * consumers, no arithmetic to drift apart.
     *
     * @template T
     * @param list<T> $keys
     * @return list<T> at most $cap entries, in input order, first and last included
     */
    private function sample(array $keys, int $cap): array
    {
        $c = count($keys);
        if ($c === 0) {
            return [];
        }
        if ($c <= $cap) {
            return $keys; // exhaustive below the cap: the equality lemma's door
        }
        $out = [];
        for ($k = 0; $k < $cap; $k++) {
            $idx       = self::spreadIndex($k, $c, $cap);
            $out[$idx] = $keys[$idx];
        }
        return array_values($out);
    }

    /**
     * The S49 inclusive-floor position map, defined once (roster-S52):
     * sample()'s k-th pick lands here, spreadRankSet()'s sampled ranks
     * are exactly these values.
     */
    private static function spreadIndex(int $k, int $c, int $cap): int
    {
        return (int) floor($k * ($c - 1) / ($cap - 1));
    }

    /**
     * The rank set pass B admits to a pair's seed list: every rank when
     * the total sits at or below the cap (exhaustive == spread — the
     * equality lemma, pinned through the reflection seam), and exactly
     * the spreadIndex() positions above it — the same map sample() walks,
     * so rank-selecting the ksorted stream reconstitutes the same seed
     * list sampling the materialised array would have.
     *
     * @return array<int, true> sampled ranks, flip-set for O(1) admission
     */
    private static function spreadRankSet(int $total, int $cap): array
    {
        $set = [];
        if ($total <= $cap) {
            for ($r = 0; $r < $total; $r++) {
                $set[$r] = true;
            }
            return $set;
        }
        for ($k = 0; $k < $cap; $k++) {
            $set[self::spreadIndex($k, $total, $cap)] = true;
        }
        return $set;
    }

    /**
     * Order-encoded candidate-pair id (roster-S53, fixing roster-069):
     * the mixed-radix int a*F+b over the two file indices, replacing the
     * old delimiter-string mint. Collision-free by construction: the
     * endpoints live in [0, F) (list offsets of the harvest input), so
     * quotient and remainder mod F recover them uniquely, and every id
     * stays below F*F. Ceiling math: the largest id is F²−1, inside
     * PHP_INT_MAX while F ≤ floor(sqrt(PHP_INT_MAX)) = 3,037,000,499 —
     * far more live TextFileTokens than any addressable scan builds.
     * Endpoints carry RANK order, not numeric order (rank-low first; its
     * index may stand higher); the encoding assumes nothing about their
     * relative values. The flat int-keyed pair map iterates in INSERTION
     * order — the creation order the extension loop must keep; a nested
     * [$a][$b] shape would regroup pairs by first endpoint and is
     * deliberately NOT used.
     *
     * @param int<0, max> $a  rank-low file index
     * @param int<0, max> $b  rank-high file index
     * @param int<0, max> $f  radix: count($files) of the harvest input
     */
    private static function pairId(int $a, int $b, int $f): int
    {
        return $a * $f + $b;
    }

    /**
     * The inverse of pairId(): [$a, $b] file indices decoded from a flat
     * id via intdiv + remainder — no string round-trip.
     *
     * @return array{0: int, 1: int}
     */
    private static function splitPairId(int $id, int $f): array
    {
        $a = intdiv($id, $f);
        return [$a, $id - $a * $f];
    }

    /**
     * Materialize one merged interval into a run, or null when the floors
     * reject it (token floor was enforced per-pair; line floor is only
     * knowable after merging).
     *
     * @param list<int> $lines
     */
    private function emit(TextFileTokens $ft, array $lines, int $start, int $end): ?TextRun
    {
        if ($end - $start < self::MIN_RUN_TOKENS) {
            return null;
        }
        $startLine = $lines[$start];
        $endLine   = $lines[$end - 1];
        if ($endLine - $startLine + 1 < self::MIN_RUN_LINES) {
            return null;
        }
        return new TextRun($ft, $start, $end, $startLine, $endLine);
    }

    /**
     * Disclosure rows for this harvest (empty in the common case).
     *
     * Five guard channels land here in one grammar, in fixed order: the
     * MAX_PAIRS eviction note; (roster-S52) the df-spread note naming how
     * many near-boilerplate keys paired from an evenly-spaced file
     * subsample and the seed-spread note, how many pairs subsampled their
     * shared-key set to MAX_SEEDS_PER_PAIR; (roster-S50) the aggregate
     * MAX_POSITION_MATCHES note naming how many seed sweeps truncated
     * their aligned-position cross-product; and (roster-S52) the work-
     * budget note, how many pairs stopped extending once
     * MAX_EXTENSION_COMPARISONS was spent.
     * The carrier is the run's scan_notes surface — summary.scan_notes in
     * the JSON payload, the audit digest and the serve report; the plain
     * CLI run does not print them, so the disclosure claim stops there.
     *
     * roster-S55: the channel ORDER above is unchanged; the push SITES now
     * ride their legs — pair-cap inline in pass A, the two spread notes at
     * the 'formed' seam, position+work at the first work-budget trip (or
     * the extension boundary when the budget never trips) — so a capped
     * run discloses while its long legs still run, never queued behind.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }
}
