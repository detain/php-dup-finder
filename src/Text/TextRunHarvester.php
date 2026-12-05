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
 *    boilerplate (doctype lines, `{`-runs) — it seeds nothing;
 *  - {@see MAX_PAIRS}: runaway pair guard for pathological corpora;
 *    the cap degrades harvest coverage honestly (a note is emitted);
 *  - {@see MAX_SEEDS_PER_PAIR}/{@see MAX_POSITION_MATCHES}: each disjoint
 *    region of a clone family needs ONE seed to extend to its maximal
 *    run, so pair work is evenly-sampled and bounded, never exhaustive;
 *    a sweep that exhausts its position budget stops early and is
 *    disclosed by a note, exactly like the pair cap (roster-S50);
 *  - {@see MIN_RUN_TOKENS}/{@see MIN_RUN_LINES}: floors below which a run
 *    is punctuation noise, not a clone.
 *
 * Determinism (roster-S50, fixing roster-055): the harvest is invariant
 * under reordering the input list. Survivors and pair seeds are sorted
 * before iteration, and every pairing takes its A/B role — and its share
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
 */
final class TextRunHarvester
{
    /** Smallest run that reports — 24 blanked tokens is a real statement, not a call. */
    public const MIN_RUN_TOKENS = 24;

    /** A run must span at least this many source lines (copy-paste is a multi-line act). */
    public const MIN_RUN_LINES = 4;

    /** Window keys appearing in more files than this are boilerplate; they never seed. */
    public const MAX_DF = 64;

    /** Runaway guard on candidate file-pairs (disclosed via a harvest note when hit). */
    public const MAX_PAIRS = 200_000;

    /** Evenly-spaced window seeds taken per candidate pair. */
    public const MAX_SEEDS_PER_PAIR = 40;

    /** Position cross-product budget per seed key per pair. */
    public const MAX_POSITION_MATCHES = 64;

    /** @var list<string> human-readable disclosure rows (caps hit etc.); CLI surfaces them verbose */
    private array $notes = [];

    /** @var int<0, max> seed sweeps whose position budget truncated, consumed (and reset) by the harvest-end note (roster-S50) */
    private int $exhaustedSweeps = 0;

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

    /** @param int<2, max> $n window width — the tier's configured ngram_size, one knob with the AST bags */
    public function __construct(private readonly int $n = 5)
    {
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
        $this->digests = new NgramFingerprint($n);
    }

    /**
     * @param list<TextFileTokens> $files
     * @return list<TextRun> maximal runs, one per (file, merged interval)
     */
    public function harvest(array $files): array
    {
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
        foreach ($files as $fi => $ft) {
            // roster-S48 (fixes roster-059): below-window files are pre-filters,
            // never candidates. A stream shorter than one window still mints
            // exactly one key because windows() EOS-pads it — but '<EOS>' is not
            // a word in the blanked alphabet (idents/numbers/strings collapse to
            // single 'I'/'N'/'S' bytes, every other byte is a ONE-character punct
            // token), so a pad key can only ever meet another pad key: the files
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
        // the minted "a\x1Fb" id orders its endpoints by rank, so the pair's
        // A/B role — which file sweeps the position cross-product outer,
        // and which prefix of MAX_POSITION_MATCHES budget the sweep visits —
        // is fixed by content, and the MAX_PAIRS eviction prefix keeps only
        // the rank-lowest pairs, again by content. Swapping the input list
        // re-derives the same roles, the same budget prefix and the same
        // runs (mirrors the engine's FindingId content-identity law).
        /** @var list<int> $rankOrder */
        $rankOrder = array_keys($files);
        usort($rankOrder, static fn (int $x, int $y): int => $files[$x]->file <=> $files[$y]->file ?: $x <=> $y);
        foreach ($rankOrder as $fi) {
            // roster-S51: $pos[$fi] enumerates this file's distinct keys in
            // exactly the order the retired $seen[$fi] table did (shared
            // first-incidence insertion), so the survivor lists below keep
            // their rank order, ksort's output, and pair determinism —
            // byte-identical to the pre-S51 census.
            foreach ($pos[$fi] ?? [] as $key => $_) {
                if ($df[$key] >= 2 && $df[$key] <= self::MAX_DF) {
                    $byKey[$key][] = $fi;
                }
            }
        }
        ksort($byKey);

        // Pair formation: files sharing at least one surviving key become
        // candidate pairs, carrying their shared-key set for seeding.
        /** @var array<string, array<string, true>> $pairKeys  "a\x1Fb" → shared keys */
        $pairKeys = [];
        $pairCount = 0;
        foreach ($byKey as $key => $fl) {
            $c = count($fl);
            for ($x = 0; $x < $c; $x++) {
                for ($y = $x + 1; $y < $c; $y++) {
                    $id = $fl[$x] . "\x1F" . $fl[$y];
                    if (!isset($pairKeys[$id])) {
                        if ($pairCount >= self::MAX_PAIRS) {
                            $this->notes[] = sprintf(
                                'token tier: candidate-pair cap %d reached; remaining files kept their seed keys but formed no new pairs this run',
                                self::MAX_PAIRS,
                            );
                            break 3;
                        }
                        $pairKeys[$id] = [];
                        $pairCount++;
                    }
                    $pairKeys[$id][$key] = true;
                }
            }
        }

        /** @var array<int, list<array{0:int, 1:int}>> $intervals  file index → [start, end) */
        $intervals = [];
        foreach ($pairKeys as $id => $keySet) {
            [$a, $b] = explode("\x1F", $id);
            $fa = $files[(int) $a];
            $fb = $files[(int) $b];
            $this->extendPair($fa->blanked(), $fb->blanked(), $pos[(int) $a], $pos[(int) $b], array_keys($keySet), $intervals, (int) $a, (int) $b);
        }

        // roster-S50 (fixes roster-055): the position budget's silent
        // decrement gets the pair cap's disclosure shape — ONE aggregate
        // line counting the seed sweeps that truncated (the pair-cap note
        // above is the grammar venue; no second dialect, no shared
        // formatter exists to reuse). The count is per (pair, seed-key)
        // sweep, reset here so a repeat harvest() reports its own spend.
        if ($this->exhaustedSweeps > 0) {
            $this->notes[] = sprintf(
                'token tier: position budget %d exhausted on %d seed sweep%s; aligned positions past the budget were not compared this run',
                self::MAX_POSITION_MATCHES,
                $this->exhaustedSweeps,
                $this->exhaustedSweeps === 1 ? '' : 's',
            );
            $this->exhaustedSweeps = 0;
        }

        // Merge overlapping/adjacent intervals per file, then floor-check.
        $runs = [];
        foreach ($intervals as $fi => $list) {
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

        return array_values(array_filter($runs));
    }

    /**
     * LCE extension for one candidate pair: every evenly-spaced seed key
     * extends its shared window positions to a maximal agreement, and
     * EVERY agreement that clears the token floor is recorded on BOTH
     * files (r1 M-1: one pair can host several disjoint clone regions —
     * keeping only the longest silently loses the others; the per-file
     * interval merge dedupes overlapping and touching runs anyway).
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
        sort($sharedKeys); // determinism over hash-map order
        $seeds = $this->sample($sharedKeys, self::MAX_SEEDS_PER_PAIR);
        $ca    = count($ta);
        $cb    = count($tb);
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
                    if ($len >= self::MIN_RUN_TOKENS) {
                        $intervals[$ia][] = [$i - $l, $i - $l + $len];
                        $intervals[$ib][] = [$j - $l, $j - $l + $len];
                    }
                }
            }
        }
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
     * @param list<string> $keys
     * @return list<string> at most $cap entries, in input order, first and last included
     */
    private function sample(array $keys, int $cap): array
    {
        $c = count($keys);
        if ($c === 0) {
            return [];
        }
        if ($c <= $cap) {
            return $keys;
        }
        $out = [];
        for ($k = 0; $k < $cap; $k++) {
            $idx       = (int) floor($k * ($c - 1) / ($cap - 1));
            $out[$idx] = $keys[$idx];
        }
        return array_values($out);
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
     * Both cap channels land here in one grammar: the MAX_PAIRS eviction
     * note, and (roster-S50) the aggregate MAX_POSITION_MATCHES note naming
     * how many seed sweeps truncated their aligned-position cross-product.
     * The carrier is the run's scan_notes surface — summary.scan_notes in
     * the JSON payload, the audit digest and the serve report; the plain
     * CLI run does not print them, so the disclosure claim stops there.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }
}
