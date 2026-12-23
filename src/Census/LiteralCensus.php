<?php
declare(strict_types=1);

namespace Phpdup\Census;

use Phpdup\Util\ControlText;

/**
 * Cross-file literal/constant census (item 3.3, master side): ingests
 * the per-file pre-aggregated rows from {@see LiteralMiner} (wire
 * shape documented there; a scalar JSON string over the mined-row
 * channel). The row arity is the wire version: the door below admits
 * only {@see LiteralMiner::WIRE_ROW_ARITY}-field rows, so a stale
 * pre-roster-S12 six-field row (no raw length) is refused by the shape
 * door alone and can never warm-trust across a producer/census version
 * swap. The census answers with the ledger the doc asks for — repeated
 * strings, order-insensitive array tables, numbers by position,
 * interpolated-SQL skeletons, and class-const/enum-case decl+use
 * tallies — plus the edit-distance FAMILY view over string entries
 * (bullet 3: "near-duplicate literal families ... drifting allow-lists").
 *
 * Memory policy, the same two-pass law as every census in this
 * namespace: counters (sites/files/roles) exist for EVERY distinct
 * (kind, hash); location samples materialise only at two sites, cap at
 * `sampleCap` with canonical ascending eviction of the HIGHEST key —
 * ascending means the one canonical LocationOrder law (roster-S15):
 * file, then the line NUMERICALLY — rows render byte-identical under
 * permuted ingest. The role tally is canonicalised at the same mint
 * (E-06/once-003): rows() hands out every role table ksort'ed by role
 * spelling, because the cross-file merge otherwise appends roles in
 * arrival order and forked ingest permuted the rendered list. Location lines
 * ride the wire's ≤ROW_CAP per-file samples, so the per-(file,entry)
 * line set is a sufficient witness, not an exhaustive list (same
 * caveat the idiom census documents).
 *
 * Report gate per bucket: 'number' additionally needs two FILES (a
 * magic value repeated in one array's positions is not yet the doc's
 * cross-codebase story); everything else needs two SITES. Rows are
 * ordered kind asc, then sites desc, files desc, hash asc (the
 * FindingId-law tie-break).
 *
 * A corrupt mined-row payload is contained master-side by PreprocessStage
 * (roster-S23, owner ruling arm a): JsonException/InvalidArgumentException
 * from the decode and admission screens skip the row into the
 * malformed_mined_rows scan-note count, and the run continues. Bare
 * \LogicException stays outside that vocabulary — an unarmed refusal or a
 * fold-consistency breach crashes loudly (Fail Fast law).
 */
final class LiteralCensus
{
    /**
     * The five report buckets — the ONE spelling of the literal kind
     * vocabulary (roster-S10, fixes roster-038). The miner emits exactly
     * these kinds; {@see self::recordFile()} refuses any other at the
     * boundary BEFORE a bucket write, so every internal reader trusts
     * membership and the sinks scaffold from this list alone.
     */
    public const BUCKET_STRING   = 'string';
    public const BUCKET_ARRAY    = 'array';
    public const BUCKET_NUMBER   = 'number';
    public const BUCKET_SKELETON = 'skeleton';
    public const BUCKET_CONST    = 'const';

    /** The bucket kinds, in `bucketTotals()` scaffold order. */
    public const BUCKETS = [
        self::BUCKET_STRING,
        self::BUCKET_ARRAY,
        self::BUCKET_NUMBER,
        self::BUCKET_SKELETON,
        self::BUCKET_CONST,
    ];

    /** Default per-entry location-sample cap. */
    public const DEFAULT_SAMPLE_CAP = 10;

    /**
     * Wire bound on the per-file sample-line list — DERIVED from the
     * miner's sealing cap {@see LiteralMiner::ROW_CAP} (roster-S11,
     * fixes roster-043: the number is spelled exactly once, in the
     * miner). A longer row is malformed at the boundary regardless of
     * which producer emitted it (the roster-S09 ingest door below).
     */
    public const MAX_WIRE_LINES = LiteralMiner::ROW_CAP;

    /** A bucket entry reports once seen at this many sites. */
    public const MIN_SITES = 2;

    /** 'number' entries also need this many distinct files. */
    public const NUMBER_MIN_FILES = 2;

    /** Family pass skipped above this many distinct string entries. */
    public const FAMILY_MAX_DISTINCT = 400;

    /**
     * Upper bound (bytes) for family-pass membership — measured on the
     * RAW literal length the wire carries (roster-S12, fixes
     * roster-037). Gating it on the display sample was unreachable:
     * samples clip at {@see LiteralMiner::SAMPLE_MAX_BYTES}, so the
     * historic `strlen($sample) > 255` test never fired, two literals
     * with identical clips folded regardless of their true lengths, and
     * long-literal exclusion silently never applied. The value rides the
     * PHP levenshtein bound unchanged; what changed is that it now
     * excludes what it always claimed to.
     */
    public const FAMILY_MAX_LEN = 255;

    /** Family members listed per family. */
    public const FAMILY_MEMBER_CAP = 10;

    /**
     * @var array<string, array{kind:string,hash:string,sample:string,rawLen:int,sites:int}> key => counters
     */
    private array $byKey = [];

    /** @var array<string, array<string, true>> key => set of files */
    private array $filesByKey = [];

    /** @var array<string, array<string,int>> key => role => occurrences */
    private array $rolesByKey = [];

    /** @var array<string, string|null> pending first location */
    private array $pending = [];

    /** @var array<string, list<string>> materialised samples (only >=2 sites) */
    private array $locations = [];

    private int $sitesTotal = 0;

    // ---- roster-S13 ingest-version memo ---------------------------------
    // The one version-guard shape, copied verbatim from roster-S14's
    // '## reuse' idiom (SubtreeCensus/CallSequenceCensus carry the same
    // fields): a private int bumped FIRST in the one ingest door, plus
    // one (version, list) memo slot for the single derived view. Every
    // writer of ingest state is recordFile() itself or a private leg it
    // calls (noteLocation/insertSample); recordFileJson() invalidates by
    // delegation. A version EQUALITY hit reuses the list; anything else
    // rebuilds. No process-wide static — all fields are per instance.

    private int $ingestVersion = 0;

    /** @var list<array{members:list<string>,sites:int,files:int}> families() memo (valid only while $familiesVersion === $ingestVersion) */
    private array $familiesMemo = [];
    private int $familiesVersion = -1;

    /** Seam gauge for the roster-S13 pins — see familiesConstructed(). */
    private int $familiesConstructed = 0;

    public function __construct(public readonly int $sampleCap = self::DEFAULT_SAMPLE_CAP)
    {
        if ($sampleCap < 1) {
            throw new \InvalidArgumentException('sampleCap must be >= 1, got ' . $sampleCap);
        }
    }

    /**
     * Boundary parse: accept the raw wire JSON, validate ONCE here, and
     * trust the decoded shape internally.
     */
    public function recordFileJson(string $file, string $payloadJson): void
    {
        $decoded = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('literal payload must decode to an array for ' . $file);
        }
        $this->recordFile($file, $decoded);
    }

    /**
     * @param list<array{0?: mixed, 1?: mixed, 2?: mixed, 3?: mixed, 4?: mixed, 5?: mixed, 6?: mixed}> $rows
     */
    public function recordFile(string $file, array $rows): void
    {
        // roster-S14 idiom VERBATIM: bump BEFORE any mutation, not after
        // the loops — a malformed row deep in the payload leaves earlier
        // rows already applied (partial ingest), so a memo built before
        // this call is stale on every path, thrown or not. The row-
        // validation throws below therefore never unseat the guard.
        $this->ingestVersion++;
        foreach ($rows as $entry) {
            // roster-S12 (fixes roster-037): the wire grew a seventh
            // positional, the RAW literal length. Row arity is the wire
            // version, and this door is its guard: a six-field row
            // predates rawLen, and ingesting one would rebuild the
            // clip-only (unreachable-gate) family state from bytes the
            // version can no longer prove complete — refused loudly,
            // never trusted. Literal rows persist in no on-disk store
            // (they ride the live worker channel and the in-memory
            // SequenceIndex pass-through only), so no cache epoch
            // carries them across versions; this shape door is the one
            // discriminator on a mixed-version wire.
            if (is_array($entry) && count($entry) === LiteralMiner::WIRE_ROW_ARITY - 1) {
                throw new \InvalidArgumentException(sprintf(
                    'stale pre-roster-S12 literal row (no raw length, wire arity is %d) in %s',
                    LiteralMiner::WIRE_ROW_ARITY,
                    $file,
                ));
            }
            if (
                !is_array($entry) || count($entry) !== LiteralMiner::WIRE_ROW_ARITY
                || !is_string($entry[0]) || !is_string($entry[1]) || !is_string($entry[2])
                || !is_string($entry[3]) || !is_int($entry[4]) || !is_array($entry[5])
                || !is_int($entry[6]) || $entry[6] < 0
            ) {
                throw new \InvalidArgumentException('malformed literal row in ' . $file);
            }
            [$kind, $hash, $sample, $role, $count, $lines, $rawLen] = $entry;
            if ($kind === '' || $hash === '' || $count < 1) {
                throw new \InvalidArgumentException('literal row needs kind/hash/count>=1 in ' . $file);
            }
            // roster-S10 (fixes roster-038): kind is vocabulary, not
            // data — a name outside BUCKETS is forged or corrupted wire.
            // Refused HERE, before any bucket write: ingested, a ghost
            // kind would auto-vivify in bucketTotals() with an
            // Undefined-array warning (phpunit failOnWarning class) and
            // render phantom rows in the sinks.
            if (!in_array($kind, self::BUCKETS, true)) {
                throw new \InvalidArgumentException(sprintf(
                    'literal row kind %s is not a census bucket in %s',
                    $kind,
                    $file,
                ));
            }
            // roster-S01 belt (fixes roster-001/-013): the miner clip
            // leaves every sample UTF-8-clean and control-free, so a
            // payload that carries a forge byte or invalid UTF-8 here
            // is forged or corrupted wire — refused with the shape
            // guards' own idiom.
            if (ControlText::containsForgeBytes($sample) || !mb_check_encoding($sample, 'UTF-8')) {
                throw new \InvalidArgumentException('literal sample must be UTF-8-clean and control-free in ' . $file);
            }
            // roster-S09 (fixes roster-035): the class law promises the
            // line sets "ride the wire's <=ROW_CAP per-file samples" —
            // the cap now binds at ingest through the idiom census' own
            // door (SubtreeCensus' wire-cap guard, mirrored idiom for
            // idiom): a longer row is malformed at the boundary
            // regardless of which producer emitted it.
            if (count($lines) > self::MAX_WIRE_LINES) {
                throw new \InvalidArgumentException(sprintf(
                    'literal row carries %d sample lines, wire cap is %d in %s',
                    count($lines),
                    self::MAX_WIRE_LINES,
                    $file,
                ));
            }
            $key = $kind . "\0" . $hash;
            if (!isset($this->byKey[$key])) {
                $this->byKey[$key]    = ['kind' => $kind, 'hash' => $hash, 'sample' => $sample, 'rawLen' => $rawLen, 'sites' => 0];
                $this->rolesByKey[$key] = [];
                $this->pending[$key]  = null;
            } elseif ($this->byKey[$key]['sample'] !== $sample || $this->byKey[$key]['rawLen'] !== $rawLen) {
                // Fail Fast: an entry hash is content; content (and its
                // raw byte length — the same content measures the same
                // length in every file) cannot change between files
                // (fold bug or corrupted payload).
                throw new \LogicException(sprintf(
                    'literal hash %s:%s carried conflicting samples or raw lengths — census determinism broken',
                    $kind,
                    substr($hash, 0, 12),
                ));
            }
            $this->byKey[$key]['sites'] += $count;
            $this->sitesTotal           += $count;
            $this->filesByKey[$key][$file] = true;
            $this->rolesByKey[$key][$role] = ($this->rolesByKey[$key][$role] ?? 0) + $count;
            foreach ($lines as $line) {
                if (!is_int($line)) {
                    throw new \InvalidArgumentException('literal sample lines must be ints in ' . $file);
                }
                $this->noteLocation($key, $file . ':' . $line);
            }
        }
    }

    /** Distinct entries enumerated (memory footprint gauge). */
    public function entryCount(): int
    {
        return count($this->byKey);
    }

    /** Total literal occurrences counted across all files. */
    public function sitesTotal(): int
    {
        return $this->sitesTotal;
    }

    public function sitesOf(string $kind, string $hash): int
    {
        return $this->byKey[$kind . "\0" . $hash]['sites'] ?? 0;
    }

    /**
     * All reportable entries, deterministic order (thresholds per the
     * class law).
     *
     * @return list<LiteralEntryRow>
     */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->byKey as $key => $b) {
            $files = count($this->filesByKey[$key]);
            if ($b['sites'] < self::MIN_SITES) {
                continue;
            }
            if ($b['kind'] === self::BUCKET_NUMBER && $files < self::NUMBER_MIN_FILES) {
                continue;
            }
            // E-06 (once-003): the role table is canonicalised AT MINT.
            // The miner ksorts its OWN per-file accumulator, but across
            // files $rolesByKey inserts roles in arrival order, so a
            // forked worker-pool ingest permuted the emitted role list
            // (use-first vs decl-first) while the counters themselves
            // stayed order-free. Sorting by the role spelling byte-wise
            // (SORT_STRING keeps numeric-looking role keys on the same
            // total order strcmp gives the arg_diff tokens) makes the
            // rendered table a pure function of corpus content — the
            // census family's survivor-invariance law, applied where
            // the roster-S15 note about "rows render byte-identical
            // under permuted ingest" had only ever covered locations.
            $roles = $this->rolesByKey[$key];
            ksort($roles, SORT_STRING);
            $rows[] = new LiteralEntryRow(
                kind:      $b['kind'],
                hash:      $b['hash'],
                sample:    $b['sample'],
                roles:     $roles,
                sites:     $b['sites'],
                files:     $files,
                locations: $this->locations[$key]
                    ?? ($this->pending[$key] !== null ? [$this->pending[$key]] : []),
            );
        }
        usort($rows, static fn(LiteralEntryRow $a, LiteralEntryRow $b): int =>
            [$a->kind, $b->sites, $b->files, $a->hash] <=> [$b->kind, $a->sites, $a->files, $b->hash]);
        return $rows;
    }

    /**
     * Per-bucket totals (entries counted at every support level, sites
     * over ALL occurrences): the summary the armed JSON block carries.
     *
     * @return array<string, array{entries:int,sites:int}>
     */
    public function bucketTotals(): array
    {
        $totals = [];
        foreach (self::BUCKETS as $kind) {
            $totals[$kind] = ['entries' => 0, 'sites' => 0];
        }
        foreach ($this->byKey as $b) {
            $totals[$b['kind']]['entries']++;
            $totals[$b['kind']]['sites']   += $b['sites'];
        }
        return $totals;
    }

    /**
     * Near-duplicate string families (bullet 3): clusters of distinct
     * string samples within a drifting-edit budget — the doc's
     * "allow-list copied and each copy adds one item".
     *
     * Deterministic: entries are visited in (kind,hash) key order, the
     * union-find merges in that order too, families sort by total sites
     * desc then first member asc. Bounded two ways: the pass is SKIPPED
     * (familiesEmpty() === with computed=false) above
     * {@see FAMILY_MAX_DISTINCT} distinct string entries, and entries
     * whose RAW literal is longer than {@see FAMILY_MAX_LEN} take no
     * part (roster-S12: the gate rides the wire's raw length, not the
     * display clip — membership exclusion and the length band below
     * both measure raw, so two literals that merely share a clipped
     * prefix cannot fold on invisible length differences). The edit
     * distance itself runs on the clipped witnesses: the raw content
     * never rides the wire (disclosed approximation — the clip is the
     * only shared bytes available).
     *
     * roster-S13 (fixes roster-018): the quadratic pass runs at most
     * once per ingest version behind the S14 version guard — re-calls
     * at a stable version return the memo, so JsonReporter's family
     * key and AuditMdReporter's literal section together pay one
     * triangle set per census, not one per read.
     *
     * @return list<array{members:list<string>,sites:int,files:int}>
     */
    public function families(): array
    {
        if ($this->familiesVersion === $this->ingestVersion) {
            return $this->familiesMemo;
        }
        if (!$this->familiesComputed()) {
            // The skipped answer is THIS version's memo too: re-calls
            // must not re-scan the cap, and the next ingest bumps the
            // version and re-asks the affordability question. The
            // quadratic pass never RAN here, so the seam gauge stays
            // flat — this branch pays no triangle.
            $this->familiesMemo    = [];
            $this->familiesVersion = $this->ingestVersion;
            return [];
        }
        $this->familiesConstructed++;
        /** @var list<string> $keys string-bucket keys in census order */
        $keys = [];
        foreach ($this->byKey as $key => $b) {
            if ($b['kind'] === self::BUCKET_STRING) {
                $keys[] = $key;
            }
        }
        usort($keys, static fn(string $a, string $b): int => $a <=> $b);

        /** @var array<string,string> $parent key => key (self = root) */
        $parent = [];
        foreach ($keys as $key) {
            $parent[$key] = $key;
        }
        $find = static function (string $x) use (&$parent): string {
            while ($parent[$x] !== $x) {
                $x = $parent[$x];
            }
            return $x;
        };
        $union = static function (string $a, string $b) use (&$parent, $find): void {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parent[$ra] = $rb; // merge toward the later scan root; order-normalised below
            }
        };

        $n = count($keys);
        for ($i = 0; $i < $n; $i++) {
            $va    = $this->byKey[$keys[$i]]['sample'];
            $rawA  = $this->byKey[$keys[$i]]['rawLen'];
            if ($rawA > self::FAMILY_MAX_LEN) {
                continue; // raw literal beyond the bound: excluded (roster-S12)
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $vb    = $this->byKey[$keys[$j]]['sample'];
                $rawB  = $this->byKey[$keys[$j]]['rawLen'];
                if ($rawB > self::FAMILY_MAX_LEN) {
                    continue; // the pair's other half is beyond the bound
                }
                // The band measures the RAW lengths (roster-S12): two
                // literals sharing a clip can still differ wildly, and
                // sample-based banding was blind to exactly that.
                $maxLen = max($rawA, $rawB);
                $minLen = min($rawA, $rawB);
                if ($maxLen - $minLen > max(2, (int) ceil(0.2 * $maxLen))) {
                    continue; // outside the length band: can't be close
                }
                // Distance rides the clipped witnesses: the closest the
                // wire lets us read (see the law note above).
                $distance = levenshtein($va, $vb);
                if ($distance <= max(2, (int) floor(0.2 * $minLen))) {
                    $union($keys[$i], $keys[$j]);
                }
            }
        }

        $groups = [];
        foreach ($keys as $key) {
            $root = $find($key);
            $groups[$root][] = $key;
        }
        $families = [];
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            usort($members, static fn(string $a, string $b): int => $a <=> $b);
            $sites  = 0;
            $files  = [];
            $listed = [];
            foreach ($members as $key) {
                $sites += $this->byKey[$key]['sites'];
                foreach (array_keys($this->filesByKey[$key]) as $file) {
                    $files[$file] = true;
                }
                $sample = $this->byKey[$key]['sample'];
                if (!in_array($sample, $listed, true) && count($listed) < self::FAMILY_MEMBER_CAP) {
                    $listed[] = $sample;
                }
            }
            sort($listed);
            $families[] = ['members' => $listed, 'sites' => $sites, 'files' => count($files)];
        }
        // roster-S15: families() emits one entry per union-find group
        // and groups are disjoint in member hashes, so two families can
        // never carry the same lowest sampled literal — a member's
        // sample fixes its hash, hence its group. members[0] already
        // closes the tuple as the final discriminator, so the old
        // trailing `?: ($a['members'][0] <=> $b['members'][0])` could
        // never fire and is gone.
        usort($families, static fn(array $a, array $b): int =>
            [-$a['sites'], $a['members'][0]] <=> [-$b['sites'], $b['members'][0]]);
        $this->familiesMemo    = $families;
        $this->familiesVersion = $this->ingestVersion;
        return $families;
    }

    /**
     * roster-S13 seam gauge: how many times the quadratic family pass
     * RAN on this instance (memo hits, and cap-skipped reads, run
     * nothing). Per instance — never a static.
     */
    public function familiesConstructed(): int
    {
        return $this->familiesConstructed;
    }

    /** Whether the family pass is affordable this run (cap breach = false). */
    public function familiesComputed(): bool
    {
        $strings = 0;
        foreach ($this->byKey as $b) {
            if ($b['kind'] === self::BUCKET_STRING && ++$strings > self::FAMILY_MAX_DISTINCT) {
                return false;
            }
        }
        return true;
    }

    /**
     * Two-pass materialisation (SubtreeCensus law): first sighting
     * parks one pending scalar, the second pairs them sorted; later
     * sightings insert ascending, evicting the highest key over cap —
     * ascending is LocationOrder's numeric-line order, not the raw
     * 'file:line' string compare (roster-S15).
     */
    private function noteLocation(string $key, string $location): void
    {
        if (isset($this->locations[$key])) {
            $this->insertSample($key, $location);
            return;
        }
        if ($this->pending[$key] === null) {
            $this->pending[$key] = $location;
            return;
        }
        $pair = [$this->pending[$key], $location];
        usort($pair, [LocationOrder::class, 'compareLocations']);
        $this->locations[$key] = array_slice($pair, 0, $this->sampleCap);
        $this->pending[$key]   = null;
    }

    /**
     * Ascending insert, evicting the highest key on overflow.
     * "Highest" is LocationOrder's numeric-line order (roster-S15);
     * equal-comparing locations are the same string — the is_int()
     * ingest door admits no alternate spellings of a line — so ties
     * are interchangeable by value and no third key exists to add.
     */
    private function insertSample(string $key, string $location): void
    {
        $list = $this->locations[$key];
        $pos  = count($list);
        while ($pos > 0 && LocationOrder::compareLocations($list[$pos - 1], $location) > 0) {
            $pos--;
        }
        array_splice($list, $pos, 0, [$location]);
        if (count($list) > $this->sampleCap) {
            array_pop($list);
        }
        $this->locations[$key] = $list;
    }
}
