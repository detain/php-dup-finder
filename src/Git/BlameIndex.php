<?php
declare(strict_types=1);

namespace Phpdup\Git;

use Phpdup\Util\ControlText;

/**
 * Item 4.2 — the parsed answer of ONE `git blame --porcelain` run.
 *
 * Porcelain grammar (git-blame(1)): a header line
 * `<sha> <orig-line> <final-line> [<num-lines>]` starts each output line;
 * the FIRST occurrence of a commit carries its metadata block (author,
 * author-time, committer-time, summary, optional `previous <sha> <path>`
 * for the boundary this commit crossed) before the tab-prefixed content
 * line; later occurrences are header + content only. That is exactly the
 * doc's "parsed once into line->(sha,author,time,msg)".
 *
 * roster-S38 (fixes roster-029) — the answer is stored as PORCELAIN RUNS,
 * not per-line entries. git prints the fourth field `<num-lines>` at each
 * blamed region's start header to declare the region's length, and one
 * header per line for every line inside it. The historic parser discarded
 * the declaration and materialized one array entry per line — the finding:
 * a 500k-line file cost ~50 MB of per-line map per blamed file, memoed
 * whole in the analyzer. The run law now:
 *
 *  - the representation is `list<array{start: int, count: int, sha: string|null}>`,
 *    each entry one maximal stretch of consecutive final lines blamed to
 *    one commit (or to the working tree, when sha is null);
 *  - the DECLARED count is consumed: it bounds the region a continuation
 *    header must fall inside to merge into the open run (`A 1 1 5` followed
 *    by the 3-field headers for lines 2..5 yields ONE run (1, 5, A), never
 *    five); a same-sha header past the declaration is a NEW region and
 *    opens a NEW run (real git re-declares with its own count there);
 *  - the headers are the per-line TRUTH and the declaration is advisory:
 *    a stored count is the number of headers that actually backed the
 *    region, so a synthetic or truncated stream (a declaration the rest of
 *    the stream never honors) degrades to the proven length — never to
 *    fabricated lines. Expansion ({@see lineMap()}) of any stream that
 *    parsed answers exactly what the old per-line map answered — the
 *    verdict surfaces are byte-identical, this is a storage change;
 *  - ORDER LAW (the pin that replaces the retired ksort): parse emits runs
 *    in strictly ascending, disjoint line order because git blames final
 *    lines 1..N in order; the cache replay door REFUSES anything else
 *    (HistoryCache's run fences) instead of silently re-sorting, so every
 *    index in the process carries stream-ordered runs. {@see lineMap()}
 *    expands ascending; {@see lastTouch()} keeps its first-wins tie law.
 *
 * Two honest wrinkles the analyzer downstream must respect:
 *  - lines whose commit is all-zero sha are NOT COMMITTED YET (working
 *    tree edits); they map to null and contribute no date. The null sha is
 *    all-zero at the repo's hash width — 40-hex in a sha1 repo, 64-hex in
 *    a sha256 one (roster-S31) — so the test is a value question, never a
 *    40-char literal;
 *  - `previous <sha> <path>` headers name the parent path of a boundary
 *    commit, and a `filename <path>` header names the path the content
 *    lived under at its blamed commit — together the rename aliases the
 *    co-change leg uses to keep credit for history under an old name.
 *
 * A malformed stream yields null from parse() — never a half-trust object;
 * the caller then reports 'unmeasurable' rather than a plausible guess.
 *
 * roster-S32 (fixes roster-008) — the metadata capture is a scrub point,
 * parse-don't-validate at the boundary: porcelain carries author names and
 * summary lines as raw repo bytes, and real git transports ESC and CR
 * through both (the commit object only forbids NUL). A `summary` line with
 * an OSC-52 payload or a trailing CR would otherwise ride `msg` into every
 * verdict string, the ownership sidecar and the HistoryCache payload
 * (which replays it verbatim on every later run). Both legs pass through
 * {@see ControlText::substitute()} HERE, so every consumer downstream —
 * including the cache store, fed only from parsed output — sees text whose
 * forge bytes are already the one visible marker. The load path
 * (fromParts) is a structural rebuild, never a porcelain re-parse, so
 * capture scrub is what keeps it clean; roster-S38's version bump means
 * the pre-run (per-line) cache rows retire through the honest version
 * gate rather than replaying raw at all.
 *
 * roster-S39 (fixes roster-052) — the metadata block parses through a
 * cheap first-word dispatch (strpos/substr + one switch) instead of an
 * up-to-12-regex cascade per line. This is a COST change, never a grammar
 * change: every stream the cascade accepted parses to the same
 * runs/commits/paths with the same captured values, and every stream it
 * rejected (prefix traps, bare keywords, empty required values, bad digit
 * shapes) still returns null — pinned byte-for-byte by
 * BlameIndexParseEquivalenceTest over captured REAL `git blame
 * --porcelain` output committed as a fixture (tests/Unit/Git/fixtures/,
 * captured at authoring time from a planted repo, no git execution inside
 * the unit test) plus the adversarial keyword/trap corpus. Ordering note
 * kept from the plan: land before roster-S41, whose narrower -L output
 * makes the cascade's per-line tax measurable.
 *
 * roster-S40 (fixes roster-053) — span queries pay O(log runs + span),
 * not O(runs): {@see lastTouch()} and {@see commitsInRange()} binary-seek
 * the FIRST run that can reach the span start (one search per query),
 * then walk the covered tail with the historic guards verbatim, so both
 * paths answer byte-identically. The seek consumes a lazily-minted
 * sortedness proof ({@see binarySearchSafe()}) — the same strictly
 * ascending-and-disjoint predicate the HistoryCache::loadBlame replay
 * fence applies on the cache door. This is DETECT-AND-DEGRADE, not
 * normalize-and-refuse: the gate cannot live at the construction doors
 * because parse() provably ACCEPTS an out-of-order synthetic stream
 * (the S39 corpus 'multi-run' case parses to overlapping starts and its
 * accept digest is frozen), HistoryCache's fence already refuses hostile
 * replays, and silently re-sorting would launder a hostile map past both
 * — so a proven-ordered index (every real git stream, every cache load)
 * takes the logarithmic seek, and a pathologically synthetic one keeps
 * the historic linear scan, answers unchanged.
 *
 * @property-read array<int, string|null> $lineSha roster-S38 BC window —
 *             the pre-run per-line map, expanded on access (see __get).
 */
final class BlameIndex
{
    /**
     * git's null sha — the uncommitted working-tree marker — is all-zero
     * at the REPOSITORY's hash width: 40-hex in sha1 repos, 64-hex in
     * sha256 ones (roster-S31). The header regex has already proven the
     * byte shape, so what remains is pure value identity: every digit is
     * a zero. A 40-char literal comparison (the historic ZERO_SHA
     * constant) would let a 64-zero header ride in as a phantom commit
     * named 'Not Committed Yet' — polluting dates verdicts with the
     * working tree's own clock.
     */
    private static function isNullSha(string $sha): bool
    {
        return $sha !== '' && strspn($sha, '0') === strlen($sha);
    }

    /**
     * @param list<array{start: int, count: int, sha: string|null}> $runs maximal blame regions, ascending and disjoint (the order law)
     * @param array<string, array{author: string, time: int, msg: string}> $commits sha -> metadata
     * @param list<string> $previousPaths path aliases seen in the stream (previous boundary headers, and filename paths differing from the blamed name)
     */
    private function __construct(
        public readonly array $runs,
        public readonly array $commits,
        public readonly array $previousPaths,
    ) {
    }

    /**
     * roster-S40: the lazily-minted sortedness proof consumed by the span
     * seek — null until the first span query scans the run list once.
     * Lazy by DESIGN: an index that never answers a span query (a parsed
     * file no member span touches, a store-only memo) pays nothing, and
     * the one-pass proof is amortized across every query an index does
     * answer. Malformed entries cannot crash either minting site because
     * the scan guards on entry shape, not by trusting it.
     */
    private ?bool $binarySearchSafe = null;

    /**
     * Rebuild an index from cached parts (HistoryCache hit path).
     *
     * The run list is taken AS GIVEN — the replay door that produced it
     * (HistoryCache::loadBlame) already refused anything not ascending and
     * disjoint, and re-sorting here would launder a hostile map past the
     * fence that exists to catch it. This is the ORDER PIN: parse order is
     * the only order.
     *
     * @param list<array{start: int, count: int, sha: string|null}> $runs
     * @param array<string, array{author: string, time: int, msg: string}> $commits
     * @param list<string> $previousPaths
     */
    public static function fromParts(array $runs, array $commits, array $previousPaths): self
    {
        sort($previousPaths);
        return new self($runs, $commits, $previousPaths);
    }

    /**
     * @return self|null null when the stream is corrupt or not blame output
     */
    public static function parse(string $porcelain): ?self
    {
        /** @var list<array{start: int, count: int, sha: string|null}> $runs */
        $runs = [];
        /** @var array{start: int, count: int, sha: string|null, claim_end: int}|null $open the run the stream is inside of */
        $open = null;
        /** @var array<string, array{author: string, time: int, msg: string}> $commits */
        $commits = [];
        /** @var array<string, true> $prevPaths parent paths seen at rename boundaries */
        $prevPaths = [];

        $curSha         = null; // sha of the header we are between
        $curLine        = null; // final-line number of that header
        $pendingAuthor  = null;
        $pendingTime    = null;
        $pendingSummary = null;
        $seenAnything   = false;

        foreach (explode("\n", $porcelain) as $raw) {
            if ($raw === '') {
                continue;
            }
            // Content line: terminates the current line's block.
            if ($raw[0] === "\t") {
                if ($curSha === null || $curLine === null) {
                    return null; // content without a header — not porcelain
                }
                if (!self::isNullSha($curSha)) {
                    if (!isset($commits[$curSha])) {
                        if ($pendingAuthor === null || $pendingTime === null || $pendingSummary === null) {
                            return null; // first occurrence must carry metadata
                        }
                        $commits[$curSha] = [
                            'author' => $pendingAuthor,
                            'time'   => $pendingTime,
                            'msg'    => $pendingSummary,
                        ];
                    }
                }
                $curSha         = null;
                $curLine        = null;
                $pendingAuthor  = null;
                $pendingTime    = null;
                $pendingSummary = null;
                $seenAnything   = true;
                continue;
            }
            // Header line: "<sha> <orig> <final> [<count>]"; the count (and
            // the metadata block) rides a commit region's FIRST header —
            // both the commit's first occurrence AND a later region of an
            // already-seen commit re-declare; inside a region the repeats
            // are 3-field. Boundary commits may carry a "^" prefix.
            // roster-S31: {40,64} hex — git hex is fixed-width per repo
            // (object-format is repo-global), one consistent form per site.
            if (preg_match('/^\^?([0-9a-f]{40,64}) (\d+) (\d+)(?: (\d+))?$/', $raw, $m) === 1) {
                $final = (int)$m[3];
                // roster-S38: the declaration is CONSUMED — a region
                // header bounds how far its continuation headers may
                // merge into the open run. Absent means one line; a
                // claimed zero (real git only ever prints 1..N) decays to
                // one honestly instead of minting an empty region.
                $claim = isset($m[4]) ? max(1, (int)$m[4]) : 1;
                // The uncommitted marker is a run like any other: git
                // prints full 4-field headers for working-tree regions
                // too, so its continuations merge under the same law.
                $runSha = self::isNullSha($m[1]) ? null : $m[1];
                if (
                    $open !== null
                    && $runSha === $open['sha']
                    && $final === $open['start'] + $open['count']
                    && $final <= $open['claim_end']
                ) {
                    $open['count']++; // continuation inside the declaration
                } else {
                    if ($open !== null) {
                        $runs[] = self::sealRun($open);
                    }
                    $open = [
                        'start'     => $final,
                        'count'     => 1,
                        'sha'       => $runSha,
                        'claim_end' => $final + $claim - 1,
                    ];
                }
                $curSha       = $m[1];
                $curLine      = $final;
                $seenAnything = true;
                continue;
            }
            // Metadata lines attach to the open header.
            if ($curSha === null) {
                return null; // metadata before any header — not porcelain
            }
            // roster-S39 (fixes roster-052): cheap first-word dispatch
            // replaces the historic up-to-12-regex cascade on every
            // metadata line. The switch admits EXACTLY the grammar the
            // cascade admitted, with the same captured values: keyword +
            // one space, then the value to end of line (values may hold
            // spaces/tabs/CR — byte-identical substrates of the old PCRE
            // captures, whose subjects never contained the \n splitter
            // already removed). Trap lines reject identically: 'authorX '
            // and 'author' bare and ' author …' (leading space) and
            // 'Author …' (uppercase) match no case; 'author-time 1x' /
            // 'author-time -5' fail the ASCII-digit screen; 'author ' /
            // 'filename ' (empty value) fail the non-empty screen while
            // 'summary ' / 'committer ' (empty value) stay accepted, just
            // as (.+) vs (.*) / a bare prefix regex decided before. The
            // keyword roster is the cascade's complete set; ORDER CANNOT
            // MATTER here because every branch claims a distinct first
            // word — the space-terminated keywords are pairwise
            // non-prefixing (author/author-mail/author-time/author-tz and
            // the committer family differ before the separator; a hyphen
            // is not a space). The `previous` line is the one arm that
            // keeps its regex: the sha is the variable MIDDLE (roster-S31
            // {40,64} law, same as the header site above), it rides rename
            // boundaries only — never the per-line tax — and the inert
            // 'previous boundary ' arm keeps its byte-prefix test.
            $sep = strpos($raw, ' ');
            $word = $sep === false ? $raw : substr($raw, 0, $sep);
            switch ($word) {
                case 'author':
                    if ($sep === false || ($value = substr($raw, $sep + 1)) === '') {
                        return null; // '/^author (.+)$/' demanded a non-empty value
                    }
                    // roster-S32: forge bytes in an author identity (real git
                    // transports ESC/CR here) become the visible marker at
                    // capture — never smuggled onward as raw bytes.
                    $pendingAuthor = ControlText::substitute($value);
                    break;
                case 'author-time':
                case 'committer-time':
                    if ($sep === false || !ctype_digit($value = substr($raw, $sep + 1))) {
                        return null; // '/^…(\d+)$/' was ASCII digits, one or more
                    }
                    $pendingTime = (int)$value; // committer-time answers "last changed"
                    break;
                case 'summary':
                    if ($sep === false) {
                        return null; // '/^summary (.*)$/' required the space, not the value
                    }
                    // roster-S32: same capture scrub on the summary leg (the
                    // OSC-52 class finding rode this line into msg). A
                    // summary carrying keyword-like text ('author fake
                    // summary …') is one opaque value here, exactly as the
                    // greedy (.*) made it.
                    $pendingSummary = ControlText::substitute(substr($raw, $sep + 1));
                    break;
                case 'previous':
                    // The sha sits in the MIDDLE of this line, so the
                    // roster-S31 {40,64} positional law stays ONE regex,
                    // verbatim from the retired cascade — a cold line
                    // (rename boundaries only) is not where the tax was,
                    // and re-implementing its backtracking would trade a
                    // proven grammar for an invented one.
                    if (preg_match('/^previous [0-9a-f]{40,64} (.+)$/', $raw, $m) === 1) {
                        $prevPaths[$m[1]] = true;
                        break;
                    }
                    if (str_starts_with($raw, 'previous boundary ')) {
                        break; // inert boundary-crossing form we do not consume
                    }
                    return null; // neither shape — the whole stream is suspect
                case 'filename':
                    // `filename <path>` states the path this content lived
                    // under AT THE BLAMED COMMIT. When blame crossed a
                    // rename it differs from the blamed file's current
                    // path — that is exactly the old name the co-change leg
                    // must keep credit for (the `previous` header covers
                    // boundary-style crossings; this covers plain rename
                    // following, which git reports only here).
                    if ($sep === false || ($value = substr($raw, $sep + 1)) === '') {
                        return null; // '/^filename (.+)$/' demanded a non-empty path
                    }
                    $prevPaths[$value] = true;
                    break;
                case 'committer':
                case 'author-mail':
                case 'author-tz':
                case 'committer-mail':
                case 'committer-tz':
                    if ($sep === false) {
                        return null; // the old prefix regexes required the space
                    }
                    break; // inert metadata we do not consume
                case 'boundary':
                    if ($raw !== 'boundary') {
                        return null; // the old pin was an exact-string match
                    }
                    break;
                default:
                    return null; // unknown grammar — treat the whole stream as suspect
            }
        }

        if (!$seenAnything) {
            return null; // empty output is not a blame answer
        }
        if ($open !== null) {
            // The proven length is stored, never the declared one: a
            // stream that ends mid-region is a truncated answer and the
            // lines the headers never named do not exist as data.
            $runs[] = self::sealRun($open);
        }
        $previousPaths = array_keys($prevPaths);
        sort($previousPaths);

        return new self($runs, $commits, array_map('strval', $previousPaths));
    }

    /**
     * Drop the bookkeeping-only region declaration from the open run.
     *
     * @param array{start: int, count: int, sha: string|null, claim_end: int} $open
     * @return array{start: int, count: int, sha: string|null}
     */
    private static function sealRun(array $open): array
    {
        return ['start' => $open['start'], 'count' => $open['count'], 'sha' => $open['sha']];
    }

    /**
     * Expand the run map to the historic per-line answer (roster-S38
     * differential and test venue). O(lines) per call — nothing that
     * wants the compact representation may route through it; production
     * consumers (lastTouch/commitsInRange) iterate the runs directly.
     *
     * @return array<int, string|null> final line number -> commit sha (null = uncommitted)
     */
    public function lineMap(): array
    {
        $map = [];
        foreach ($this->runs as $run) {
            for ($offset = 0; $offset < $run['count']; $offset++) {
                $map[$run['start'] + $offset] = $run['sha'];
            }
        }
        return $map;
    }

    /**
     * roster-S38 BC window: the pre-run `lineSha` property reads as the
     * expansion above. The compact map is the source of truth; this leg
     * exists so the representation change cannot silently break a named
     * consumer (the tests/Integration quotePath pin), and it is a
     * documented retirement candidate the moment that file moves — the
     * O(lines) expansion is exactly the shape roster-029 indicted, so no
     * src/ consumer may route through it.
     *
     * @return array<int, string|null>
     */
    public function __get(string $name): array
    {
        if ($name === 'lineSha') {
            return $this->lineMap();
        }
        throw new \Error('Undefined property: ' . self::class . '::$' . $name);
    }

    public function __isset(string $name): bool
    {
        return $name === 'lineSha';
    }

    /**
     * roster-S40: the one-time sortedness proof over the run list. The
     * predicate is exactly the replay fence's law (HistoryCache::loadBlame
     * refuses anything else on the cache door): every start sits strictly
     * after the previous run's last line, so starts AND ends ascend and
     * runs are disjoint — the precondition the binary seek below consumes.
     * Malformed entries (non-array, non-int start/count) prove nothing and
     * keep the historic scan, which is where such a map answers today.
     */
    private function binarySearchSafe(): bool
    {
        if ($this->binarySearchSafe === null) {
            $safe        = true;
            $previousEnd = null;
            foreach ($this->runs as $run) {
                if (
                    !is_array($run)
                    || !isset($run['start'], $run['count'])
                    || !is_int($run['start'])
                    || !is_int($run['count'])
                ) {
                    $safe = false;
                    break;
                }
                if ($previousEnd !== null && $run['start'] <= $previousEnd) {
                    $safe = false;
                    break;
                }
                $previousEnd = $run['start'] + $run['count'] - 1;
            }
            $this->binarySearchSafe = $safe;
        }
        return $this->binarySearchSafe;
    }

    /**
     * roster-S40: binary-seek the index of the FIRST run that can reach
     * line $spanStart (sound only under {@see binarySearchSafe()}): the
     * last run whose start is at or before the line answers if its own
     * last line reaches it, otherwise its successor is the first candidate.
     * Runs before the returned index are provably out of reach of the
     * span, and every walk still applies the historic per-run guards.
     */
    private function firstIntersectingRun(int $spanStart): int
    {
        $runs = $this->runs;
        $lo   = 0;
        $hi   = count($runs) - 1;
        $t    = -1; // last index with a start at or before $spanStart
        while ($lo <= $hi) {
            $mid = $lo + intdiv($hi - $lo, 2);
            if ($runs[$mid]['start'] <= $spanStart) {
                $t  = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($t >= 0 && $runs[$t]['start'] + $runs[$t]['count'] - 1 >= $spanStart) {
            return $t;
        }
        return $t + 1;
    }

    /**
     * Latest committed touch of the inclusive line span, or null when no
     * committed line answers (all-uncommitted span, or a span outside the
     * blamed file — both are honest unknowns).
     *
     * roster-S40: on a proven-ordered index the walk SEEKS its first
     * intersecting run via {@see firstIntersectingRun()} and stops at the
     * historic `start > end` break; the guards below are the pre-search
     * body verbatim, so a straddling span reads the same commits the
     * per-line walk read, in the same order, and the first-wins tie law
     * is preserved byte-for-byte. Null-sha runs answer as they did:
     * skipped, contributing no date.
     *
     * @return array{sha: string, time: int, msg: string}|null
     */
    public function lastTouch(int $start, int $end): ?array
    {
        $runs = $this->runs;
        $best = null;
        $i    = $this->binarySearchSafe() ? $this->firstIntersectingRun($start) : 0;
        $stop = count($runs);
        for (; $i < $stop; $i++) {
            $run = $runs[$i];
            if ($run['start'] > $end) {
                break; // ascending starts: the span is behind us
            }
            if ($run['sha'] === null || $run['start'] + $run['count'] - 1 < $start) {
                continue;
            }
            $commit = $this->commits[$run['sha']] ?? null;
            if ($commit === null) {
                return null; // dangling reference: refuse to half-answer
            }
            if ($best === null || $commit['time'] > $best['time']) {
                $best = ['sha' => $run['sha'], 'time' => $commit['time'], 'msg' => $commit['msg']];
            }
        }
        return $best;
    }

    /**
     * Every committed sha whose lines fall in the inclusive span.
     *
     * roster-S40: seeked walk, same slice of runs the historic scan
     * visited on an ordered index; the sorted answer list is untouched
     * arithmetic (the set rides array_keys + sort exactly as before).
     *
     * @return list<string>
     */
    public function commitsInRange(int $start, int $end): array
    {
        $runs = $this->runs;
        $set  = [];
        $i    = $this->binarySearchSafe() ? $this->firstIntersectingRun($start) : 0;
        $stop = count($runs);
        for (; $i < $stop; $i++) {
            $run = $runs[$i];
            if ($run['start'] > $end) {
                break; // ascending starts: the span is behind us
            }
            if ($run['sha'] === null || $run['start'] + $run['count'] - 1 < $start) {
                continue;
            }
            if (!isset($this->commits[$run['sha']])) {
                return []; // corrupt — callers treat empty as no answer
            }
            $set[$run['sha']] = true;
        }
        $list = array_keys($set);
        sort($list);
        return array_map('strval', $list);
    }

    /**
     * Does this index COMPLETELY answer every requested window? True iff
     * every line of every window sits inside a run, and every run
     * intersecting a window carries either git's null sha (an uncommitted
     * line is a complete answer) or a sha that resolves in the commit map.
     *
     * roster-S41: this is the timeout-salvage proof gate. A 124 capture is
     * only usable when nothing is missing — and what makes the question
     * decidable is the proven-length seal in parse() (roster-S38): stored
     * counts are headers-backed, so a stream truncated mid-run narrates
     * fewer lines than its windows need and this walk finds the gap
     * instead of laundering a stale slice. Gaps between the arms' windows
     * are NOT missing: the scoped capture never promised those lines.
     *
     * @param list<array{start: int, end: int}> $windows
     */
    public function coversWindows(array $windows): bool
    {
        if ($windows === []) {
            return false; // nothing was asked, so nothing was answered
        }
        /** @var list<array{start: int, end: int}> $ordered */
        $ordered = [];
        foreach ($windows as $window) {
            if (
                !is_array($window) || !isset($window['start'], $window['end'])
                || !is_int($window['start']) || !is_int($window['end'])
                || $window['start'] < 1 || $window['start'] > $window['end']
            ) {
                return false;
            }
            $ordered[] = ['start' => $window['start'], 'end' => $window['end']];
        }
        usort($ordered, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $runs = $this->runs;
        usort($runs, static function (array $a, array $b): int {
            $sa = isset($a['start']) && is_int($a['start']) ? $a['start'] : PHP_INT_MAX;
            $sb = isset($b['start']) && is_int($b['start']) ? $b['start'] : PHP_INT_MAX;
            return $sa <=> $sb;
        });

        foreach ($ordered as $window) {
            $pos  = $window['start'];
            $stop = $window['end'];
            foreach ($runs as $run) {
                if (
                    !is_array($run) || !isset($run['start'], $run['count'])
                    || !is_int($run['start']) || !is_int($run['count']) || $run['count'] < 1
                ) {
                    return false; // a malformed run proves nothing
                }
                $end = $run['start'] + $run['count'] - 1;
                if ($end < $pos && $run['start'] <= $stop) {
                    continue; // fully behind the uncovered frontier
                }
                if ($run['start'] > $stop) {
                    break; // sorted starts: the window is behind us
                }
                if (!array_key_exists('sha', $run)) {
                    return false; // a run with no sha field proves nothing
                }
                $sha = $run['sha'];
                if ($sha !== null && !(is_string($sha) && isset($this->commits[$sha]))) {
                    return false; // dangling reference inside the window
                }
                if ($run['start'] <= $pos) {
                    $pos = max($pos, $end + 1);
                }
            }
            if ($pos <= $stop) {
                return false; // an unnarrated line: the capture is incomplete
            }
        }
        return true;
    }

    /**
     * Commit metadata, or null for an unknown sha.
     *
     * @return array{author: string, time: int, msg: string}|null
     */
    public function commit(string $sha): ?array
    {
        return $this->commits[$sha] ?? null;
    }
}
