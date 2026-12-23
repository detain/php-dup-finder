<?php
declare(strict_types=1);

namespace Phpdup\Census;

use Phpdup\Util\ControlText;

/**
 * Cross-file call-protocol census (item 3.5): aggregates the ordered
 * callee-name lists captured per file by {@see CallSequenceMiner}
 * (wire shape documented there) into shared PROTOCOLS — contiguous
 * windows of length MIN_WINDOW..MAX_WINDOW over each list — with the
 * doc's exact report posture: "Report each protocol with its sites and
 * a table of constant arguments that differ."
 *
 * Memory policy mirrors {@see SubtreeCensus} (the two-pass law that
 * keeps the 80GB posture alive):
 *  - support counters (sites, files, per-slot argument witnesses,
 *    extension edges) exist for EVERY distinct window key — ints and
 *    small sets only;
 *  - location samples materialise only once a window reaches two
 *    sites (first sighting parks one pending occurrence, the second
 *    pairs them), capped at `sampleCap` with the canonical ascending
 *    location insert ({@see LocationOrder}: file, then the line
 *    NUMERICALLY — roster-S15) evicting the HIGHEST key on overflow — the
 *    surviving sample is invariant under record/interleave order
 *    (forked worker-pool ingest included);
 *  - the per-slot constant-argument table is corpus-COMPLETE: the
 *    miner already caps one occurrence's tokens, so counting every
 *    occurrence's tokens per (window, slot) stays bounded by token
 *    variety, not corpus size (the 79-false/1-true cURL story renders
 *    in full, not through the sample).
 *
 * Nested-family suppression (§5c) is the SAME shared rule the idiom
 * census runs: maximalRows() drops a window contained in an equally-
 * or more-frequent larger window (edges are the immediate extensions
 * observed at each site — [a,b] sits under [x,a,b] and [a,b,y]), so a
 * four-call protocol reports once instead of drowning its own prefixes
 * and infixes in noise.
 *
 * Rows are ordered sites desc, files desc, then key asc (the
 * FindingId-law tie-break); keys join names with NUL — a byte no
 * qualified PHP name can contain — so the sort is pure content order.
 * The per-slot arg_diff value list rides the same law (E-06): count
 * desc, then the token spelling compared with strcmp — a total order,
 * because PHP array-key normalisation makes numeric-looking tokens int
 * keys and the census accepts several spellings of one value ("10" vs
 * "10.0" tie under <=> smart comparison but never under strcmp).
 * The claim is ENFORCED at admission (roster-S06): recordList refuses
 * NUL-bearing (indeed any forge-byte) names, lines below 1, and
 * non-positional fields, so no wire record can join a key family it
 * never occurred in.
 *
 * The name index (per distinct callee token: sites + per-file lines
 * bounded below) additionally answers the item 3.2 follow-on: helper
 * CALLER counts ("Env::bool() — 6 callers, 9 inline re-implementations"
 * — the first half was missing until this leg). roster-S16 indexes both
 * query doors: noteName also maintains a file→token reverse index (so
 * calleeTokensIn reads only that file's tokens — no full-corpus scan per
 * query) and sitesForMethod reads a lazy lowercase-key bucket built
 * behind the SAME ingest-version guard as the rows memos (the nameIndex
 * is only ever read frozen — a query never observes a half-built
 * bucket). eng-24 windows the calleeTokensIn line test itself: a lazy
 * per-file ascending (line, token) slice on the same guard replaces the
 * per-token linear scan, set-identically (the equality is pinned
 * differential against a test-local legacy reference).
 * The join's location sample is now bounded AT ACCUMULATION
 * through the one insertBounded eviction venue, so the law that holds
 * of the window samples — canonical ascending insert, evicting the
 * HIGHEST key, order-invariant survivors — holds everywhere.
 *
 * A corrupt mined-row payload is contained master-side by PreprocessStage
 * (roster-S23, owner ruling arm a): JsonException/InvalidArgumentException
 * from the decode and admission screens skip the row into the
 * malformed_mined_rows scan-note count, and the run continues. Bare
 * \LogicException stays outside that vocabulary — an unarmed refusal or a
 * fold-consistency breach crashes loudly (Fail Fast law).
 */
final class CallSequenceCensus
{
    /** Default per-window location-sample cap. */
    public const DEFAULT_SAMPLE_CAP = 10;

    /** Shortest protocol mined (the letter's "sequences", plural). */
    public const MIN_WINDOW = 2;

    /** Longest protocol window enumerated. */
    public const MAX_WINDOW = 4;

    /** A protocol reports once seen at this many sites (doc: >=2). */
    public const MIN_SITES = 2;

    /** Per-(token, file) call lines retained for span-exclusion. */
    public const MAX_LINES_PER_NAME_FILE = 16;

    /**
     * @var array<string, array{names: list<string>, length: int, sites: int}> key => counters
     */
    private array $byKey = [];

    /** @var array<string, array<string, true>> key => set of files */
    private array $filesByKey = [];

    /** @var array<string, array<int, array<string, int>>> key => slot => token => occurrences */
    private array $argBySlot = [];

    /** @var array<string, array<int, int>> key => slot => occurrences with NO token there */
    private array $argNone = [];

    /** @var array<string, null|array{file: string, line: int}> pending first occurrence (only >=2 materialise) */
    private array $pending = [];

    /**
     * @var array<string, list<array{file: string, line: int}>> materialised
     *      samples (only >=2 sites); parallel counters never store args
     *      here — the corpus-complete arg tables above replace sampling.
     */
    private array $locations = [];

    /** @var array<string, array<string, int>> parentKey => childKey => co-occurrences */
    private array $edges = [];

    /**
     * @var array<string, array{sites: int, lines: array<string, list<int>>, overflow: array<string, int>}>
     *      callee token => occurrence counters (helper caller join)
     */
    private array $nameIndex = [];

    /**
     * @var array<string, array<string, true>> file => token => present
     *      (roster-S16): the reverse projection of nameIndex's per-file
     *      line lists, marked at noteName time, so calleeTokensIn reads
     *      one file's token set instead of folding the whole index.
     *      Cardinality is bounded by the SAME (token, file) pairs the
     *      line lists already hold — a bool slot, no new asymptotic class.
     */
    private array $tokensByFile = [];

    private int $sitesTotal = 0;

    // ---- roster-S14 ingest-version memo (verbatim sibling of the
    // SubtreeCensus shape; the idiom roster-S13 copies for
    // LiteralCensus::families()) --------------------------------------
    private int $ingestVersion = 0;

    /** @var list<CallProtocolRow> rows() memo (valid only while $rowsVersion === $ingestVersion) */
    private array $rowsMemo = [];
    private int $rowsVersion = -1;

    /** @var list<CallProtocolRow> maximalRows() memo (same guard, own slot) */
    private array $maximalMemo = [];
    private int $maximalVersion = -1;

    // ---- roster-S16 query-index memo: the sitesForMethod lowercase-key
    // bucket rides the SAME ingest-version discipline as the rows memos.
    // It is derived lazily from the frozen nameIndex on first use after
    // each bump (build-into-local, publish-list-then-stamp-version), so
    // no read path can observe a half-built bucket and no query can be
    // served from a stale one; rows()/maximalRows() never consult it. --
    /** @var array<string, array<string, true>> lowercase match key => token set */
    private array $methodBucket = [];
    private int $bucketVersion = -1;

    // ---- eng-24 (PERF, read-side): the calleeTokensIn windowed line
    // lookup materialises ONE ascending (line, token) slice per queried
    // file (plus that file's overflowed-token list) from the frozen
    // roster-S16 reverse row, behind the same ingest-version guard as
    // every other lazy structure here. Zero behavior move: the slice
    // carries exactly the retained lines and overflow marks the legacy
    // per-token linear scan walked, so the answer SET is identical —
    // the equality is proven differential in the step's test pins. ----
    /**
     * @var array<string, array{pairs: list<array{0:int,1:string}>, overflow: list<string>}>
     *      file => windowed-lookup projection of the name index
     */
    private array $lineTokenIndex = [];
    private int $lineTokenVersion = -1;

    /** Seam gauge for the eng-24 memo pins — see lineTokenIndexBuilt(). */
    private int $lineTokenBuilt = 0;

    /** Seam gauge for the roster-S14 pins — see rowsConstructed(). */
    private int $rowsConstructed = 0;

    public function __construct(public readonly int $sampleCap = self::DEFAULT_SAMPLE_CAP)
    {
        if ($sampleCap < 1) {
            throw new \InvalidArgumentException('sampleCap must be >= 1, got ' . $sampleCap);
        }
    }

    /**
     * Boundary parse: accept the raw wire JSON, validate ONCE here, and
     * trust the decoded shape internally (mirrors the idiom census).
     */
    public function recordFileJson(string $file, string $payloadJson): void
    {
        $decoded = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('calls payload must decode to an array for ' . $file);
        }
        $this->recordFile($file, $decoded);
    }

    /**
     * @param list<array{names?: mixed, lines?: mixed, args?: mixed, firstLine?: mixed, lastLine?: mixed}> $records
     */
    public function recordFile(string $file, array $records): void
    {
        // roster-S14: bump BEFORE any mutation (a malformed record
        // deep in the list leaves earlier records already applied —
        // partial ingest must invalidate the memo on every path).
        // recordFileJson() delegates here, so the two public ingest
        // doors share the one bump; noteName/noteLocation/insertSample
        // are private and run only inside this flow.
        $this->ingestVersion++;
        foreach ($records as $record) {
            $this->recordList($file, $record);
        }
    }

    /**
     * @param array{names?: mixed, lines?: mixed, args?: mixed, firstLine?: mixed, lastLine?: mixed} $record
     */
    private function recordList(string $file, array $record): void
    {
        $names = $record['names'] ?? null;
        $lines = $record['lines'] ?? null;
        $args  = $record['args'] ?? null;
        if (!is_array($names) || !is_array($lines) || !is_array($args)) {
            throw new \InvalidArgumentException('calls record needs names/lines/args arrays in ' . $file);
        }
        // roster-S06 belt (fixes roster-034): positional-list law. The
        // window-key spine joins NAMES with NUL and the loops below pair
        // names/lines/args by index, so a JSON-OBJECT decode (string
        // keys) must never ride in: it would pair the fields by key
        // equality instead of position, and object insertion order is
        // payload-writable. Honest-minimal choice: refuse at admission
        // (not normalise-at-decode-with-key-loss) — see the step impl.
        if (!array_is_list($names) || !array_is_list($lines) || !array_is_list($args)) {
            throw new \InvalidArgumentException('calls record names/lines/args must be positional lists in ' . $file);
        }
        $n = count($names);
        if ($n === 0 || count($lines) !== $n || count($args) !== $n) {
            throw new \InvalidArgumentException('calls record fields must be index-parallel in ' . $file);
        }
        $flat = [];
        foreach ($names as $i => $name) {
            if (!is_string($name) || $name === '' || !is_int($lines[$i])) {
                throw new \InvalidArgumentException('calls record names/lines must be string/int in ' . $file);
            }
            // roster-S01 belt (fixes roster-001/-013): names ride the
            // window-key spine (a forge byte there would collide the
            // "\0"-joined keys) — the same refusal grammar as tokens.
            // This is also the arm that MAKES the class-docblock claim
            // ("a byte no qualified PHP name can contain") load-bearing
            // on the wire: NUL is in ControlText::FORGE_BYTES, so a
            // crafted name can never merge two window families into one
            // support counter (roster-S06 / roster-034).
            if (ControlText::containsForgeBytes($name) || !mb_check_encoding($name, 'UTF-8')) {
                throw new \InvalidArgumentException('calls record names must be UTF-8-clean and control-free in ' . $file);
            }
            // roster-S06 belt (fixes roster-014): a line below 1 is
            // outside any file the census describes — and the capped
            // location sample insert-ascends while evicting the HIGHEST
            // key, so one forged negative line permanently pushes real
            // locations out of the surviving window. Floor at 1 (the
            // miner already honours it: max(1, getStartLine())).
            if ($lines[$i] < 1) {
                throw new \InvalidArgumentException('calls record lines must be >= 1 in ' . $file);
            }
            $argRow = $args[$i];
            if (!is_array($argRow) || !array_is_list($argRow)) {
                // roster-S06: the message already claimed "lists" —
                // now the claim is enforced, same admission law as the
                // top-level fields (an object row is key-order data).
                throw new \InvalidArgumentException('calls record args must be lists in ' . $file);
            }
            $tokens = [];
            foreach ($argRow as $token) {
                // Wire-format guard: an EMPTY token is
                // a producer bug, never data — the miner spells real
                // empty-string arguments as "''" so legitimate shapes
                // flow through and this refusal stays meaningful.
                if (!is_string($token) || $token === '') {
                    throw new \InvalidArgumentException('calls record arg tokens must be non-empty strings in ' . $file);
                }
                // roster-S01 belt (fixes roster-001/-013): the miner
                // clip keeps tokens UTF-8-clean and control-free; a
                // payload that carries otherwise is forged wire —
                // refused with the guard block's own idiom.
                if (ControlText::containsForgeBytes($token) || !mb_check_encoding($token, 'UTF-8')) {
                    throw new \InvalidArgumentException('calls record arg tokens must be UTF-8-clean and control-free in ' . $file);
                }
                $tokens[] = $token;
            }
            $flat[] = ['name' => $name, 'line' => $lines[$i], 'tokens' => $tokens];
        }

        // Name index: every named call occurrence once (helper join).
        foreach ($flat as $call) {
            $this->noteName($call['name'], $file, $call['line']);
        }

        // roster-S07 (fixes roster-019): one name column per list. The
        // per-occurrence work inside the window loop was an
        // array_slice($flat) copy plus up to TWO array_map closure walks
        // re-deriving what a single array_column already knows. Now the
        // 'name' column is minted once per list, the window key is an
        // implode over an array_slice of that STRING column, and the
        // first-sighting names are recovered by exploding the key. The
        // explode is exact BECAUSE of the guard block above: line 173's
        // ControlText::containsForgeBytes($name) admission refusal (NUL is
        // in FORGE_BYTES) makes 'no name contains the delimiter' enforced
        // law, not a hope — the step's correctness rides that weld
        // (roster-S06). Multi-byte, backslash-, quote- and slash-embedded
        // names all survive the round trip: NUL is the only boundary.
        // The arg-slot and location legs now index $flat directly (the
        // per-window $slice copy is gone), so every stored value — key,
        // first-sighting names, support counters, samples, edges — is the
        // byte-identical output of the old shape; the existing pins hold.
        $names = array_column($flat, 'name');

        // Window enumeration (contiguous, MIN_WINDOW..MAX_WINDOW).
        for ($k = self::MIN_WINDOW; $k <= self::MAX_WINDOW && $k <= $n; $k++) {
            for ($i = 0; $i + $k <= $n; $i++) {
                $key = implode("\0", array_slice($names, $i, $k));
                if (!isset($this->byKey[$key])) {
                    $meta = ['names' => explode("\0", $key), 'length' => $k, 'sites' => 0];
                    $this->byKey[$key]      = $meta;
                    $this->argBySlot[$key]  = [];
                    $this->argNone[$key]    = [];
                    $this->pending[$key]    = null;
                }
                $this->byKey[$key]['sites']++;
                $this->sitesTotal++;
                $this->filesByKey[$key][$file] = true;
                for ($j = 0; $j < $k; $j++) {
                    $tokens = $flat[$i + $j]['tokens'];
                    if ($tokens === []) {
                        $this->argNone[$key][$j] = ($this->argNone[$key][$j] ?? 0) + 1;
                        continue;
                    }
                    foreach ($tokens as $token) {
                        $this->argBySlot[$key][$j][$token] = ($this->argBySlot[$key][$j][$token] ?? 0) + 1;
                    }
                }
                $this->noteLocation($key, ['file' => $file, 'line' => $flat[$i]['line']]);

                // Edges to the immediate extensions existing at this site.
                if ($k < self::MAX_WINDOW) {
                    if ($i > 0) {
                        $left = $names[$i - 1] . "\0" . $key;
                        $this->edges[$left][$key] = ($this->edges[$left][$key] ?? 0) + 1;
                    }
                    if ($i + $k < $n) {
                        $right = $key . "\0" . $names[$i + $k];
                        $this->edges[$right][$key] = ($this->edges[$right][$key] ?? 0) + 1;
                    }
                }
            }
        }
    }

    /** Distinct enumerated windows (memory footprint gauge). */
    public function windowCount(): int
    {
        return count($this->byKey);
    }

    /** Total window occurrences counted across all files. */
    public function sitesTotal(): int
    {
        return $this->sitesTotal;
    }

    public function sitesOf(string $key): int
    {
        return $this->byKey[$key]['sites'] ?? 0;
    }

    public function filesOf(string $key): int
    {
        return isset($this->filesByKey[$key]) ? count($this->filesByKey[$key]) : 0;
    }

    /**
     * All protocol rows (suppression NOT applied — the raw census a
     * consumer may filter by its own thresholds), deterministic order.
     *
     * roster-S14: memoised per instance behind the ingest-version guard
     * — one CallProtocolRow construction set per version; the
     * MIN_SITES filter already ran before construction inside the
     * shared build loop.
     *
     * @return list<CallProtocolRow>
     */
    public function rows(): array
    {
        if ($this->rowsVersion === $this->ingestVersion) {
            return $this->rowsMemo;
        }
        $rows = [];
        foreach ($this->byKey as $key => $b) {
            if ($b['sites'] < self::MIN_SITES) {
                continue;
            }
            $rows[] = $this->buildRow($key, $b);
        }
        usort($rows, static fn(CallProtocolRow $a, CallProtocolRow $b): int =>
            [$b->sites, $b->files, $a->names] <=> [$a->sites, $a->files, $b->names]);
        $this->rowsMemo    = $rows;
        $this->rowsVersion = $this->ingestVersion;
        return $rows;
    }

    /**
     * Rows after the §5c nested-family suppression — THE maximal-
     * protocol census the reporting lane renders (a window drops iff
     * some observed larger window containing it is equally or more
     * frequent; chains fall out with no recursion, no order
     * dependence — shared rule, same as idioms).
     *
     * roster-S14: both filters (MIN_SITES and the keep-set) run BEFORE
     * construction, so dropped windows never pay sampleLocations() or
     * argDiffFor(); the survivor list is memoised in its own slot. The
     * comparator is a total order (sites desc, files desc, names asc —
     * keys unique), so sorting the kept subset equals the old
     * filter-after-rows() list: output byte-identical.
     *
     * @return list<CallProtocolRow>
     */
    public function maximalRows(): array
    {
        if ($this->maximalVersion === $this->ingestVersion) {
            return $this->maximalMemo;
        }
        $support = [];
        foreach ($this->byKey as $key => $b) {
            $support[$key] = $b['sites'];
        }
        $keep = array_flip(NestedFamilySuppression::keepMaximal($support, $this->edges));

        $rows = [];
        foreach ($this->byKey as $key => $b) {
            if ($b['sites'] < self::MIN_SITES || !isset($keep[$key])) {
                continue;
            }
            $rows[] = $this->buildRow($key, $b);
        }
        usort($rows, static fn(CallProtocolRow $a, CallProtocolRow $b): int =>
            [$b->sites, $b->files, $a->names] <=> [$a->sites, $a->files, $b->names]);
        $this->maximalMemo    = $rows;
        $this->maximalVersion = $this->ingestVersion;
        return $rows;
    }

    /**
     * Cumulative CallProtocolRow constructions by rows()/maximalRows()
     * on THIS instance (roster-S14 seam gauge, per-instance — no
     * static): the memo pins assert it stays flat across re-calls at
     * one version, the suppression pin asserts a maximalRows() pass on
     * a fresh instance constructs exactly count(keep) rows (dropped
     * windows never reach the arg/location legs).
     */
    public function rowsConstructed(): int
    {
        return $this->rowsConstructed;
    }

    /**
     * One CallProtocolRow from the counters of a window key (shared by
     * both read lanes so their field arithmetic stays a single
     * definition).
     *
     * @param array{names: list<string>, length: int, sites: int} $b
     */
    private function buildRow(string $key, array $b): CallProtocolRow
    {
        $this->rowsConstructed++;
        return new CallProtocolRow(
            names:     $b['names'],
            length:    $b['length'],
            sites:     $b['sites'],
            files:     count($this->filesByKey[$key]),
            locations: $this->sampleLocations($key),
            argDiff:   $this->argDiffFor($key),
        );
    }

    /**
     * Call-site counters for one helper method (item 3.2 follow-on:
     * the "6 callers" half). v1 join is receiver-blind on purpose:
     * a token matches when it ends `::method` (class part ignored —
     * `Foo::m`, `\A\Foo::m` and `self::m` all count) or equals the
     * bare method name (MethodCall capture is receiver-blind, and a
     * same-named global function joins too — over-count risk,
     * disclosed). PHP method names are case-insensitive; matching
     * folds case (the miner keeps as-written spellings).
     *
     * Occurrences inside the helper's own definition span are
     * excluded so recursion never self-counts; the exclusion reads
     * the per-(token,file) line lists capped at
     * {@see self::MAX_LINES_PER_NAME_FILE} — beyond the cap the
     * overflowed occurrences all count as EXTERNAL (worst honest
     * direction, disclosed).
     *
     * roster-S16: the matched tokens come from the lazy lowercase-key
     * bucket (one hash lookup per query, no full-corpus fold), and the
     * location sample is bounded AT ACCUMULATION through the one
     * insertBounded venue — the returned list is the `sampleCap`
     * lowest sites in canonical ascending order, byte-identical to the
     * old full-collect + end-sort + slice survivors: LocationOrder is
     * total up to byte identity of the 'file:line' spelling, so the
     * cap-lowest multiset cannot depend on arrival order, and a
     * cap-splitting run of duplicates keeps the same bytes either way.
     *
     * @return array{callers: int, locations: list<string>}
     */
    public function sitesForMethod(string $method, string $defFile = '', int $defStart = 0, int $defEnd = 0): array
    {
        $needle    = strtolower($method);
        $callers   = 0;
        $locations = [];
        foreach ($this->tokensMatching($needle) as $token => $_present) {
            $entry = $this->nameIndex[$token];
            foreach ($entry['lines'] as $file => $lines) {
                $external = 0;
                foreach ($lines as $line) {
                    if ($defFile !== '' && $file === $defFile && $line >= $defStart && $line <= $defEnd) {
                        continue; // the helper's own body: not its caller
                    }
                    $external++;
                    $locations = self::insertBounded(
                        $locations,
                        $file . ':' . $line,
                        [LocationOrder::class, 'compareLocations'],
                        $this->sampleCap,
                    );
                }
                $external += $entry['overflow'][$file] ?? 0; // capped lines count as external
                $callers  += $external;
            }
        }
        // roster-S15 law still owns the shape: the surviving list is the
        // canonical numeric-line order (a plain sort() is string-
        // lexicographic: at digit boundaries 'a.php:10' would outrank
        // 'a.php:2'). Bounded accumulation replaced the roster-S15
        // end-sort + slice, which now sits inside the one insertBounded
        // venue the per-window samples already ride.
        return [
            'callers'   => $callers,
            'locations' => $locations,
        ];
    }

    /**
     * roster-S16 query leg: the indexed callee tokens whose two match
     * legs (the lower-cased CensusNames::shortName, and the `::`-tail
     * of the lower-cased token — exactly the legs sitesForMethod used
     * to compare pairwise) equal one lower-cased needle. The bucket is
     * derived lazily from the frozen nameIndex behind the same
     * ingest-version guard as the rows memos; tokens keep their
     * nameIndex insertion order inside each bucket, so a query walks
     * the same relative order the full-corpus fold walked. A token
     * whose two legs coincide is present once (set-keyed).
     *
     * @return array<string, true>
     */
    private function tokensMatching(string $needle): array
    {
        if ($this->bucketVersion !== $this->ingestVersion) {
            $bucket = [];
            foreach ($this->nameIndex as $token => $_counter) {
                $bare    = strtolower($token);
                $tailPos = strrpos($bare, '::');
                $tail    = $tailPos === false ? $bare : substr($bare, $tailPos + 2);
                $bucket[CensusNames::shortName($bare)][$token] = true;
                $bucket[$tail][$token]                         = true;
            }
            $this->methodBucket = $bucket;
            $this->bucketVersion = $this->ingestVersion;
        }
        return $this->methodBucket[$needle] ?? [];
    }

    /** Distinct callee tokens indexed (gauge for probes/tests). */
    public function tokenCount(): int
    {
        return count($this->nameIndex);
    }

    /**
     * Item 6.4 (THEME): the distinct callee tokens of one file's line
     * window — the theming lane's span-scoped vocabulary read over the
     * roster-S16 file→token reverse index the same noteName leg
     * maintains (no second mining pass, §5c one-walker law: the index is
     * a projection of the name index, not a fresh walk of the corpus).
     *
     * A token matches when any retained line for (token, file) falls
     * inside [startLine, endLine], OR the (token, file) list overflowed
     * the cap — then its unretained occurrences count as INSIDE, the
     * opposite assumption to {@see self::sitesForMethod()}'s exclusion
     * (there, overflow counted EXTERNAL so caller counts could not
     * inflate; here, over-inclusion is the worst honest direction for a
     * theme seed: a 17-call-per-file helper is exactly the vocabulary
     * signal a theme wants, and dropping it would silently thin the
     * grouping). Disclosed, like the sibling law.
     *
     * eng-24 (PERF, zero behavior move): the theming lane calls this once
     * per reported cluster member, so the old shape — every distinct
     * token of the file linearly scanning its retained-line list — paid
     * O(tokens × lines) per call. The read now consults one lazily built
     * ascending (line, token) slice per file ({@see
     * self::lineTokenIndexFor()}): a binary lower-bound locates the
     * window and a forward walk collects the members in O(log n +
     * window + overflow). The membership law above is carried verbatim
     * from the linear scan (retained lines AND the overflow arm), the
     * retained data is the SAME nameIndex rows, and the emission venue
     * is the same final sort — so the answer is set-identical by
     * construction, which the step's differential pins prove against a
     * test-local legacy reference rather than merely assert. This leg
     * is READ-side only: no ingest ordering (the E-06 sort/total-order
     * law) moves.
     *
     * Tokens are returned as-written (the miner's spelling), ascending.
     *
     * @return list<string>
     */
    public function calleeTokensIn(string $file, int $startLine, int $endLine): array
    {
        $index = $this->lineTokenIndexFor($file);
        $pairs = $index['pairs'];
        $total = count($pairs);

        // Binary lower bound: the first pair whose retained line reaches
        // startLine. The inclusive boundary rides the `<` arm — a line
        // equal to startLine is a member, so $lo lands ON it, not past
        // it (the eng-24 mutation pin reddens if the mid-arm flips).
        $lo = 0;
        $hi = $total;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($pairs[$mid][0] < $startLine) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        // $member is NUL-PREFixed on purpose: admission (roster-S06)
        // refuses NUL in any name, so the prefix is injective and keeps
        // set keys from collapsing a numeric-spelled token ("123") into
        // an int array key — the legacy scan emitted the (string) cast,
        // so the slice must round-trip strings byte-identically.
        $member = [];
        for ($i = $lo; $i < $total && $pairs[$i][0] <= $endLine; $i++) {
            $member["\0" . $pairs[$i][1]] = true;
        }
        foreach ($index['overflow'] as $token) {
            $member["\0" . $token] = true;
        }

        $hits = [];
        foreach (array_keys($member) as $key) {
            $hits[] = substr((string) $key, 1);
        }
        sort($hits);
        return $hits;
    }

    /**
     * eng-24 read-side projection: the ONE ascending (line, token) slice
     * per file plus its overflowed-token list, built lazily from the
     * frozen roster-S16 reverse row behind the same ingest-version guard
     * as the rows memos and the method bucket (build-into-local, publish
     * then stamp, reset-whole-cache on any bump). The slice duplicates
     * no new data class: every pair is a retained line the linear scan
     * already walked (≤ MAX_LINES_PER_NAME_FILE per (token, file)), and
     * only queried files ever materialise. The (line, token) comparator
     * is a total order — distinct tokens share a line at most once each
     * per spelling, strcmp never ties on distinct spellings — so the
     * built slice is a pure function of the frozen index, and window
     * membership (the existential line test plus the unconditional
     * overflow arm) cannot depend on build order.
     *
     * @return array{pairs: list<array{0:int,1:string}>, overflow: list<string>}
     */
    private function lineTokenIndexFor(string $file): array
    {
        if ($this->lineTokenVersion !== $this->ingestVersion) {
            $this->lineTokenIndex  = [];
            $this->lineTokenVersion = $this->ingestVersion;
        }
        $cached = $this->lineTokenIndex[$file] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $pairs    = [];
        $overflow = [];
        foreach ($this->tokensByFile[$file] ?? [] as $token => $_) {
            foreach ($this->nameIndex[$token]['lines'][$file] ?? [] as $line) {
                $pairs[] = [$line, (string) $token];
            }
            if (isset($this->nameIndex[$token]['overflow'][$file])) {
                $overflow[] = (string) $token;
            }
        }
        usort($pairs, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: strcmp($a[1], $b[1]));

        $built = ['pairs' => $pairs, 'overflow' => $overflow];
        $this->lineTokenIndex[$file] = $built;
        $this->lineTokenBuilt++;
        return $built;
    }

    /**
     * Cumulative per-file (line, token) slices built by calleeTokensIn
     * on THIS instance (eng-24 seam gauge, per-instance like
     * rowsConstructed()): the memo pins assert repeat queries of one
     * file at one ingest version build once, and the stale-memo arm
     * asserts a late recordFile rebuilds on the next query.
     */
    public function lineTokenIndexBuilt(): int
    {
        return $this->lineTokenBuilt;
    }

    // ---------------------------------------------------------------- state

    /**
     * Two-pass materialisation (SubtreeCensus law, verbatim posture):
     * first sighting parks one pending scalar; the second pairs them
     * sorted; later sightings insert ascending, evicting the HIGHEST
     * key over the cap. A one-site window never grows a list.
     *
     * @param array{file: string, line: int} $occurrence
     */
    private function noteLocation(string $key, array $occurrence): void
    {
        $location = $occurrence['file'] . ':' . $occurrence['line'];
        if (isset($this->locations[$key])) {
            $this->insertSample($key, $occurrence);
            return;
        }
        if ($this->pending[$key] === null) {
            $this->pending[$key] = $occurrence;
            return;
        }
        $pair = [$this->pending[$key], $occurrence];
        usort($pair, [LocationOrder::class, 'compare']);
        // sampleCap may be 1: the fresh pair must trim to the cap too.
        $this->locations[$key] = array_slice($pair, 0, $this->sampleCap);
        $this->pending[$key]   = null; // release the scalar
    }

    /**
     * Ascending insert into the capped list, evicting the highest key
     * on overflow. The order is the one canonical LocationOrder law
     * (roster-S15); equal-comparing occurrences serialise to the same
     * 'file:line' string (the ingest door admits only is_int() lines,
     * the canonical spelling of a number) so survivors are identical
     * by value — a third key is impossible to justify and absent.
     * roster-S16: the insert itself is the ONE bounded-insert dialect
     * below, shared with the sitesForMethod join — no second eviction
     * grammar exists to drift.
     *
     * @param array{file: string, line: int} $occurrence
     */
    private function insertSample(string $key, array $occurrence): void
    {
        $this->locations[$key] = self::insertBounded(
            $this->locations[$key],
            $occurrence,
            [LocationOrder::class, 'compare'],
            $this->sampleCap,
        );
    }

    /**
     * The ONE bounded-insert dialect (roster-S16): ascending insert
     * under a caller-supplied comparator, evicting the HIGHEST key
     * over the cap. Both capped location surfaces of this census route
     * through it — the per-window samples (occurrence arrays under
     * LocationOrder::compare) and the sitesForMethod join (serialised
     * 'file:line' strings under LocationOrder::compareLocations) —
     * because the comparator is a total order up to byte identity of
     * the sample value, which makes the cap-lowest survivor multiset
     * invariant under arrival order (forked worker-pool ingest, and a
     * bucket-driven query order, included).
     *
     * @template T
     * @param list<T> $list
     * @param T $item
     * @param callable(T, T): int $compare
     * @return list<T>
     */
    private static function insertBounded(array $list, mixed $item, callable $compare, int $cap): array
    {
        $pos = count($list);
        while ($pos > 0 && $compare($list[$pos - 1], $item) > 0) {
            $pos--;
        }
        array_splice($list, $pos, 0, [$item]);
        if (count($list) > $cap) {
            array_pop($list);
        }
        return $list;
    }

    /**
     * @return list<string>
     */
    private function sampleLocations(string $key): array
    {
        $list = $this->locations[$key] ?? [];
        return array_map(static fn(array $o): string => $o['file'] . ':' . $o['line'], $list);
    }

    /**
     * Slot-major differing-argument table from the corpus-complete
     * counters (values cap {@see CallProtocolRow::ARG_VALUES_PER_SLOT}
     * per slot, count desc then token asc; `none` rides the holes).
     *
     * @return list<array{slot:int,call:string,values:list<array{token:string,sites:int}>,none:int}>
     */
    private function argDiffFor(string $key): array
    {
        $table = [];
        foreach ($this->byKey[$key]['names'] as $slot => $callName) {
            $counts = $this->argBySlot[$key][$slot] ?? [];
            $none   = $this->argNone[$key][$slot] ?? 0;
            if ($counts === []) {
                continue; // nothing to differ: the slot is pure hole
            }
            if (count($counts) < 2 && $none === 0) {
                continue; // one universal constant across all sites: no difference to table
            }
            // E-06 (once-035): total-order tie-break on the value list.
            // array_keys returns a MIXED int|string list — PHP normalises
            // canonical-decimal tokens (the miner's Int_ spelling, e.g.
            // "10") into int keys — and the old array-spaceship's string
            // leg used PHP's smart comparison: two distinct spellings of
            // equal numeric value ("10" vs "10.0", or a forged "01" vs
            // "1") compared 0, so the tied pair kept its $counts
            // insertion order and forked worker-pool ingest permuted the
            // rendered table. strval + strcmp is byte-lexicographic and
            // never returns 0 for distinct spellings (key normalisation
            // makes the serialised spellings distinct — a canonical "10"
            // cannot also live as a string key), so the value list is a
            // pure function of corpus content, exactly the census
            // family's survivor-invariance law. The strval'd spellings
            // now also honour the row contract's token:string shape:
            // an int-keyed token could previously reach the JSON block
            // as a NUMBER where the schema says string.
            $order = array_map('strval', array_keys($counts));
            usort($order, static fn(string $a, string $b): int =>
                ($counts[$b] <=> $counts[$a]) ?: strcmp($a, $b));
            $values = [];
            foreach (array_slice($order, 0, CallProtocolRow::ARG_VALUES_PER_SLOT) as $token) {
                $values[] = ['token' => $token, 'sites' => $counts[$token]];
            }
            $table[] = ['slot' => $slot, 'call' => $callName, 'values' => $values, 'none' => $none];
        }
        return $table;
    }

    private function noteName(string $token, string $file, int $line): void
    {
        if (!isset($this->nameIndex[$token])) {
            $this->nameIndex[$token] = ['sites' => 0, 'lines' => [], 'overflow' => []];
        }
        // roster-S16: one idempotent set-mark per occurrence keeps the
        // reverse projection exact (retained-line and overflow files
        // alike) — the same (token, file) pair the line lists below
        // already remember, so no new memory class joins the census.
        $this->tokensByFile[$file][$token] = true;
        $this->nameIndex[$token]['sites']++;
        $lines = $this->nameIndex[$token]['lines'][$file] ?? [];
        if (count($lines) < self::MAX_LINES_PER_NAME_FILE) {
            $lines[] = $line;
            $this->nameIndex[$token]['lines'][$file] = $lines;
            return;
        }
        $this->nameIndex[$token]['overflow'][$file] =
            ($this->nameIndex[$token]['overflow'][$file] ?? 0) + 1;
    }
}
